-- Daily snapshot of all data into kv_backups at 01:00 UTC (03:00 Cairo), kept 30 days
create extension if not exists pg_cron;
select cron.schedule('eagle-daily-backup', '0 1 * * *', $$select public.eagle_backup()$$);
