# RootStock v2 Architecture Guide

RootStock v2 is built with **Laravel + Inertia.js + Vue 3 + Tailwind CSS + SQLite (WAL)**.

## Directory Structure

```text
app/
├── Console/Commands/       # Artisan CLI (MigrateV1Database.php, BackupDatabase.php)
├── Http/
│   ├── Controllers/        # HTTP endpoints returning Inertia pages or downloads
│   ├── Middleware/         # HandleInertiaRequests.php (shared auth & flash props)
│   └── Requests/           # FormRequest validation classes
├── Models/                 # Eloquent ORM models (1 per database table)
└── Services/               # Domain & infrastructure services (DashboardService, BackupService, LegacyPasswordVerifier)

routes/
├── web.php                 # Browser & Inertia routes
└── console.php             # Scheduled commands (daily database snapshots)

database/
├── database.sqlite         # Live v2 SQLite database (WAL mode, gitignored)
├── migrations/             # Schema migrations
├── factories/              # Test factories
└── seeders/                # Seeders

resources/
├── views/app.blade.php     # Root Inertia HTML shell
├── css/app.css             # Tailwind CSS v4 entry & RootStock theme tokens
└── js/
    ├── app.js              # Vue 3 + Inertia + Ziggy boot
    ├── lib/utils.js        # cn() class-merging helper
    ├── Layouts/            # AppLayout.vue, AuthLayout.vue
    ├── Pages/              # Inertia pages grouped by module (Dashboard.vue, Auth/, Backups/, Profile/)
    └── Components/
        ├── ui/             # Reusable UI primitives (Button, Card, Badge, Input)
        └── <Feature>/      # Feature-specific widgets (Dashboard/RevenueChart.vue, etc.)

backups/
├── v1-original/            # Original loose rootstock.db & Excel sheets (gitignored)
└── ...                     # Timestamped snapshots (mirrored to C:\Users\crljs\Backups\RootStock)
```

## Request Flow

1. `public/index.php` boots `bootstrap/app.php`.
2. `routes/web.php` routes the request through middleware (`auth`, `HandleInertiaRequests`) to a controller in `app/Http/Controllers/`.
3. The controller delegates business logic/queries to `app/Services/*` and `app/Models/*` and returns `Inertia::render('PageName', $props)`.
4. Inertia renders `resources/views/app.blade.php` on first load and swaps Vue components from `resources/js/Pages/` seamlessly on navigation.
