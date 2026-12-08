# Upgrade Guide

# 1.x to 2.x

- [Pulse now hashes keys itself on MySQL](https://github.com/laravel/pulse/pull/495). This is required if you are using MySQL. MySQL 9.6 removed the `MD5()` function that Pulse's `key_hash` generated columns used, and MySQL 9.6 will not start while those columns exist. After updating Pulse, publish Pulse's migrations, overwriting the existing files, and run them before upgrading MySQL:

```shell
php artisan vendor:publish --tag=pulse-migrations --force
php artisan migrate
```

The new migration migrates your existing data. On MySQL, it copies each Pulse table into a new table with a plain `key_hash` column, fills that column, rebuilds the indexes, and swaps the new table in. This takes around 10 to 15 seconds per million rows, and Pulse will not record data on MySQL until it has run.

The migration only changes tables on MySQL, where `MD5()` is no longer available in generated columns from MySQL 9.6. On MariaDB, PostgreSQL, and SQLite it does nothing, and Pulse keeps generating the key hash in the database as before.

# Beta to 1.x

- [SQL highlighting configuration was moved to the dashboard component](https://github.com/laravel/pulse/pull/356). This is required if you are disabling SQL highlighting.
- [Auto-incrementing IDs were added to Pulse's tables](https://github.com/laravel/pulse/pull/142). This is recommended if you are using a configuration that requires tables to have a unique key on every table, e.g., PlanetScale.
- [The TEXT columns were made MEDIUMTEXT columns in the `pulse_` tables](https://github.com/laravel/pulse/pull/185). This is recommend to support longer content values, such as long SQL queries.
- [Pulse's migrations are now published to the application](https://github.com/laravel/pulse/pull/81). This is recommend so you can have complete control over the migrations as needed.
- [`pulse:check` now dispatches events roughly every second](https://github.com/laravel/pulse/pull/314). It is recommended to use the new `throttle` function when performing work on specific intervals.
