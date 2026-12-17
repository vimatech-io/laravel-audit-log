# Database setup

Privileges and version requirements per database engine.

## On PostgreSQL

Use version 11 or later. The trigger uses `EXECUTE FUNCTION`. On PostgreSQL 10 and earlier the migration fails with a syntax error.

## On MySQL and MariaDB

If binary logging is on (the default on most managed hosts), creating the trigger needs the `SUPER` privilege. Do one of these before you migrate:

- Grant `SUPER` to the account that runs the migration.
- Set `log_bin_trust_function_creators = 1` on the server.

Without either, the migration fails with MySQL error 1419. It never skips the trigger silently.

## On SQLite

No extra privilege is needed.
