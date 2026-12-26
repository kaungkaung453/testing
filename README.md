# Veterinary Clinic & Pet Care Website

Graduation project (Topic #11) by **Kaung Sithu**, **Thiha Thu**, and **Yan Naing Win**.

## Tech Stack
- PHP 8.2 (PDO)
- MariaDB 10.4
- Bootstrap 5

## Local Setup (XAMPP)
1. Clone this repository into `C:\xampp\htdocs\vet-clinic`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. For a fresh installation, open `http://localhost/phpmyadmin` and import `database/schema_v2.sql` to create `pawcare_v2`. Then import `database/seed_v2.sql` for demonstration data.
4. Copy `config/db.example.php` to `config/db.local.php` unless the local file already exists. Set the username and password for your existing MariaDB account in the local file. Git ignores this file. Keep credentials out of the example and never commit the local file.
5. Open `http://localhost/vet-clinic/public/login.php`.

## Demo Accounts
- **Admin:** `admin@vetclinic.local` / `password`
- **Vet:** `vet1@vetclinic.local` / `password`
- **Customer:** `customer@vetclinic.local` / `password`
