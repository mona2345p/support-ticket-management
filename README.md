# Support Ticket Management System

A role-based support ticket management system built with **Laravel 13**, **Filament 5**, **Livewire 4**, and **MySQL**.

The application provides dedicated workspaces for administrators, supervisors, agents, and customers to manage support requests securely and efficiently.

## Features

- Four dedicated panels: Admin, Supervisor, Agent, and Customer.
- Role-based access control using Spatie Laravel Permission.
- Ticket creation, assignment, tracking, and status management.
- Customer-visible replies and internal notes.
- Department-based ticket organization.
- Ticket activity history.
- Dashboard metrics and reports.
- CSV and XLSX exports with access restrictions.
- Private ticket attachments.
- Queued email notifications.
- Authorization policies and data visibility scopes.

## Technology Stack

- PHP 8.4+
- Laravel 13
- Filament 5
- Livewire 4
- MySQL
- Spatie Laravel Permission
- Pest
- Vite

## User Roles

| Role | Responsibility |
|---|---|
| Admin | Full system administration |
| Supervisor | Department and team supervision |
| Agent | Handling and responding to tickets |
| Customer | Creating and tracking support tickets |

## Requirements

- PHP 8.4 or later
- Composer
- Node.js and npm
- MySQL 8.4 or compatible version

## Installation

Clone the repository:

```bash
git clone https://github.com/mona2345p/support-ticket-management.git
cd support-ticket-management
```

Install dependencies:

```bash
composer install
npm install
```

Create the environment file:

```bash
cp .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

Configure your database credentials in `.env`, then run:

```bash
php artisan migrate --seed
npm run build
```

## Running the Application

Start the Laravel development server:

```bash
php artisan serve
```

Start the queue worker in a separate terminal:

```bash
php artisan queue:work
```

## Application Panels

- Admin: `/admin`
- Supervisor: `/supervisor`
- Agent: `/agent`
- Customer: `/customer`

## Testing

Run the automated test suite:

```bash
php artisan test
```

Run Laravel Pint:

```bash
vendor/bin/pint
```

## Security

The application uses role-based authorization, policies, scoped data visibility, and private file storage to protect customer information and internal ticket data.

## License

This project is developed as a personal software project.