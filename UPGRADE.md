# Upgrade Guide

# MySQL 9.6 Support

- [Pulse now hashes keys itself on MySQL](https://github.com/laravel/pulse/pull/495). This is required if you are using MySQL. MySQL 9.6 removed the `MD5()` function that Pulse's `key_hash` generated columns used, and MySQL 9.6 will not start while those columns exist. After updating Pulse, publish and run the new migration before upgrading MySQL. Pulse will not record data on MySQL until this migration has run.

```shell
php artisan vendor:publish --tag=pulse-upgrade-migrations
php artisan migrate
```

# Beta to 1.x

- [SQL highlighting configuration was moved to the dashboard component](https://github.com/laravel/pulse/pull/356). This is required if you are disabling SQL highlighting.
- [Auto-incrementing IDs were added to Pulse's tables](https://github.com/laravel/pulse/pull/142). This is recommended if you are using a configuration that requires tables to have a unique key on every table, e.g., PlanetScale.
- [The TEXT columns were made MEDIUMTEXT columns in the `pulse_` tables](https://github.com/laravel/pulse/pull/185). This is recommend to support longer content values, such as long SQL queries.
- [Pulse's migrations are now published to the application](https://github.com/laravel/pulse/pull/81). This is recommend so you can have complete control over the migrations as needed.
- [`pulse:check` now dispatches events roughly every second](https://github.com/laravel/pulse/pull/314). It is recommended to use the new `throttle` function when performing work on specific intervals.
