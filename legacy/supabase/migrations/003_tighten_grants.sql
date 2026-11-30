-- helper functions: signed-in users only; trigger function: nobody calls it directly
revoke execute on function public.is_admin() from public, anon;
revoke execute on function public.is_active() from public, anon;
revoke execute on function public.has_any_page(text[]) from public, anon;
revoke execute on function public.can_read_key(text) from public, anon;
revoke execute on function public.can_write_key(text) from public, anon;
revoke execute on function public.oplog_stamp() from public, anon, authenticated;
grant execute on function public.is_admin() to authenticated;
grant execute on function public.is_active() to authenticated;
grant execute on function public.has_any_page(text[]) to authenticated;
grant execute on function public.can_read_key(text) to authenticated;
grant execute on function public.can_write_key(text) to authenticated;
