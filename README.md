# Veterinary Clinic & Pet Care Website

Graduation project (Topic #11) by **Kaung Sithu**, **Thiha Thu**, and **Yan Naing Win**.

## Tech Stack
- PHP 8.2 (PDO)
- MariaDB 10.4
- Bootstrap 5

## Phase 9 on Windows XAMPP

PawCare runs on [localhost](http://localhost/vet-clinic/public/login.php). The working site uses the restricted application login in explicit migrated mode. The database reviewer is provisioned, and historical classification review is disabled in the website.

- **New local installation** — follow the [fresh installation procedure](database/deployment/README.md#fresh-installation). The CLI uses both SQL files and installs the complete enforcement package. Importing the SQL files manually leaves the application unable to verify its database.
- **Existing original v2 database** — follow the [controlled migration procedure](database/deployment/README.md#existing-database-migration). It requires a verified backup and an approved database-specific manifest.
- **Already deployed** — leave the database, users and local configuration in place. The installation checks compare against an initial data set and can fail after legitimate activity.

The [deployment guide](database/deployment/README.md) covers the Windows configuration, privileges, verification evidence, backup and recovery. Keep `config/db.local.php`, credentials, encrypted stores and archives outside Git. The legacy `config/db.example.php` format does not configure the migrated Windows Apache site.

## Release restrictions

The demonstration accounts have publicly known credentials. **Rotate every demo password before any public deployment**, including those previously published in this repository. Give the reviewing administrator an individual login before considering web review. Keep the site restricted to loopback pending a separate security review. Other applications running under the same Apache LocalSystem identity share its access to the site's files.
