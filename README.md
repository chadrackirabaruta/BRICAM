# BRICAM | Production & Sales Management System

A full-stack Laravel application designed to manage day-to-day operations for a brick manufacturing and sales business, from production and stock movement to customer sales, receipts and payroll.

[![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com/) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/) [![Livewire](https://img.shields.io/badge/Livewire-3-FB70A9?style=flat-square)](https://livewire.laravel.com/) [![Vite](https://img.shields.io/badge/Vite-6-646CFF?style=flat-square&logo=vite&logoColor=white)](https://vite.dev/)

## Business overview

BRICAM brings manufacturing records, stock transport, sales, customer information and staff management into one application. It helps users follow business transactions and generate operational reports without maintaining separate systems for each department.

## Features

| Module | Capabilities |
| --- | --- |
| Dashboard | Production, transport and sales visualizations |
| Production | Production entries, summaries and reports |
| Inventory & transport | Stock types, movement records, remaining production and stock summaries |
| Customers & sales | Customer management, sales records, payment recording and receipts |
| Reporting | PDF and CSV exports; receipt email workflows |
| Employee management | Employee records and employee types |
| Payroll | Salary and wage records, categories and exports |
| User management | Session-based authentication, account management and role fields |

## Technical architecture

BRICAM follows Laravel's Model-View-Controller (MVC) architecture.

```mermaid
flowchart TD
    A[Browser: Blade and JavaScript] --> B[Laravel routes and middleware]
    B --> C[Application controllers]
    C --> D[Eloquent models]
    D --> E[(Relational database)]
    C --> F[Reports and receipt generation]
    F --> A
```

- **Backend:** PHP 8.2+, Laravel 12, Eloquent ORM
- **Frontend:** Blade, Livewire, Alpine.js, Bootstrap, Tailwind CSS and Vite
- **Database:** Relational data models and Laravel migrations (SQLite is the example configuration)
- **Authentication:** Laravel session-based authentication and Breeze components
- **Reporting:** PDF and CSV generation with Dompdf and other reporting libraries
- **Testing:** PHPUnit and Laravel feature tests

## Explore the source

| Directory | Responsibility |
| --- | --- |
| [app/Http/Controllers](app/Http/Controllers) | Request handling and business operations |
| [app/Models](app/Models) | Database models and relationships |
| [resources/views](resources/views) | User interface templates |
| [routes](routes) | Web routes and location API route definitions |
| [database/migrations](database/migrations) | Database schema |
| [tests/Feature](tests/Feature) | Feature and authentication tests |

The repository includes routes for location lookup and business workflows. API authentication and production deployment configuration should be reviewed before exposing API endpoints publicly.

## Local development

Requirements: PHP 8.2 or newer, Composer, Node.js and npm.

```bash
git clone https://github.com/chadrackirabaruta/BRICAM.git
cd BRICAM
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Configure the local database in `.env`. For SQLite, create an empty `database/database.sqlite` file before migrating; for another supported database, configure its connection details instead.

```bash
php artisan migrate
npm run build
php artisan serve
```

Review the seeders and configure your own development user and reference data if required. Use only a local test database and never use example credentials in production.

Run the included tests:

```bash
php artisan test
```

## Project contribution

Developed by [Chadrack Irabaruta](https://github.com/chadrackirabaruta), a full-stack software developer with experience designing database-driven business applications, implementing backend and frontend workflows, and integrating application services.

This repository showcases the application's source code. Some authentication, authorization, configuration and deployment areas require further review before production use.

## Contact

[GitHub profile](https://github.com/chadrackirabaruta) · [LinkedIn](https://www.linkedin.com/in/irabaruta-chadrack-375999208/)
