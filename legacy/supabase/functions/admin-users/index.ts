// Eagle – user management (runs on the server with the service role key)
// actions: setup (first owner only) | create | update | reset | delete
import { createClient } from "npm:@supabase/supabase-js@2.45.4";

const URL = Deno.env.get("SUPABASE_URL")!;
const SERVICE = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY")!;
const DOMAIN = "eagle.local"; // usernames become internal emails: <username>@eagle.local
const PAGES = ["suppliers", "supaccts", "inventory", "accessories", "printing", "expenses", "clients", "cutting"];

const cors = {
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Headers": "authorization, x-client-info, apikey, content-type",
  "Access-Control-Allow-Methods": "POST, OPTIONS",
};
const out = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), { status, headers: { ...cors, "Content-Type": "application/json" } });
const fail = (msg: string, status = 400) => out({ error: msg }, status);

const cleanUn = (s: unknown) => String(s ?? "").trim().toLowerCase();
const validUn = (un: string) => /^[a-z0-9._-]{2,40}$/.test(un);
const cleanPages = (p: unknown) => (Array.isArray(p) ? p.filter((x) => PAGES.includes(String(x))).map(String) : []);

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") return new Response("ok", { headers: cors });
  if (req.method !== "POST") return fail("method", 405);

  const admin = createClient(URL, SERVICE, { auth: { persistSession: false } });
  let body: Record<string, unknown>;
  try { body = await req.json(); } catch { return fail("bad json"); }
  const action = String(body.action ?? "");

  // ── first owner account: only while no profile exists ──
  if (action === "setup") {
    const { count } = await admin.from("profiles").select("id", { count: "exact", head: true });
    if ((count ?? 0) > 0) return fail("already_setup", 409);
    const un = cleanUn(body.username), name = String(body.name ?? "").trim(), pw = String(body.password ?? "");
    if (!name || !validUn(un)) return fail("bad_username");
    if (pw.length < 6) return fail("short_password");
    const { data, error } = await admin.auth.admin.createUser({ email: `${un}@${DOMAIN}`, password: pw, email_confirm: true });
    if (error || !data.user) return fail(error?.message ?? "create_failed");
    const { error: e2 } = await admin.from("profiles").insert({ id: data.user.id, name, username: un, role: "admin", pages: [], active: true });
    if (e2) { await admin.auth.admin.deleteUser(data.user.id); return fail(e2.message); }
    return out({ ok: true });
  }

  // ── everything else: caller must be an active admin ──
  const token = (req.headers.get("Authorization") ?? "").replace(/^Bearer\s+/i, "");
  const { data: who } = await admin.auth.getUser(token);
  if (!who?.user) return fail("unauthorized", 401);
  const { data: me } = await admin.from("profiles").select("*").eq("id", who.user.id).single();
  if (!me || !me.active || me.role !== "admin") return fail("forbidden", 403);

  const activeAdmins = async (exceptId?: string) => {
    let q = admin.from("profiles").select("id", { count: "exact", head: true }).eq("role", "admin").eq("active", true);
    if (exceptId) q = q.neq("id", exceptId);
    const { count } = await q;
    return count ?? 0;
  };

  if (action === "create") {
    const un = cleanUn(body.username), name = String(body.name ?? "").trim(), pw = String(body.password ?? "");
    const role = body.role === "admin" ? "admin" : "user";
    if (!name || !validUn(un)) return fail("bad_username");
    if (pw.length < 6) return fail("short_password");
    const { data: ex } = await admin.from("profiles").select("id").eq("username", un).maybeSingle();
    if (ex) return fail("username_taken", 409);
    const { data, error } = await admin.auth.admin.createUser({ email: `${un}@${DOMAIN}`, password: pw, email_confirm: true });
    if (error || !data.user) return fail(error?.message ?? "create_failed");
    const { error: e2 } = await admin.from("profiles").insert({
      id: data.user.id, name, username: un, role, pages: role === "admin" ? [] : cleanPages(body.pages), active: true,
    });
    if (e2) { await admin.auth.admin.deleteUser(data.user.id); return fail(e2.message); }
    return out({ ok: true, id: data.user.id });
  }

  const id = String(body.id ?? "");
  const { data: target } = await admin.from("profiles").select("*").eq("id", id).maybeSingle();
  if (!target) return fail("not_found", 404);

  if (action === "update") {
    const patch: Record<string, unknown> = {};
    if (body.name !== undefined) { const n = String(body.name).trim(); if (!n) return fail("bad_name"); patch.name = n; }
    if (body.role !== undefined) patch.role = body.role === "admin" ? "admin" : "user";
    if (body.pages !== undefined) patch.pages = cleanPages(body.pages);
    if (body.active !== undefined) patch.active = !!body.active;
    if (patch.role === "admin") patch.pages = [];
    const losesAdmin = target.role === "admin" && target.active && (patch.role === "user" || patch.active === false);
    if (losesAdmin && (await activeAdmins(id)) < 1) return fail("last_admin", 409);
    const { error } = await admin.from("profiles").update(patch).eq("id", id);
    if (error) return fail(error.message);
    // a stopped user is signed out everywhere
    if (patch.active === false) await admin.auth.admin.updateUserById(id, { ban_duration: "876000h" });
    if (patch.active === true) await admin.auth.admin.updateUserById(id, { ban_duration: "none" });
    return out({ ok: true });
  }

  if (action === "reset") {
    const pw = String(body.password ?? "");
    if (pw.length < 6) return fail("short_password");
    const { error } = await admin.auth.admin.updateUserById(id, { password: pw });
    if (error) return fail(error.message);
    return out({ ok: true });
  }

  if (action === "delete") {
    if (id === me.id) return fail("self", 409);
    if (target.role === "admin" && target.active && (await activeAdmins(id)) < 1) return fail("last_admin", 409);
    const { error } = await admin.auth.admin.deleteUser(id); // profile row goes with it (on delete cascade)
    if (error) return fail(error.message);
    return out({ ok: true });
  }

  return fail("unknown_action");
});
