<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

## Business & Project Context

Read `docs/README.md` to locate project knowledge before making domain or architecture changes:

- `docs/architecture/` — Technical layout and system design.
- `docs/business/` — Business context, pricing policies, and nursery workflows.
- `docs/decisions/` — Recorded business and engineering decisions.
- `docs/plans/` — Roadmaps and upcoming feature plans.
- `docs/todos/` — Queued tasks and step-by-step to-do lists.
- `docs/private/` — Local-only (gitignored) sales data and private notes, when present.

## Communication Style

- Always respond in plain, non-technical, everyday language.
- After completing each request, briefly tell the user only what changed from their point of view (features, screens, buttons, behavior, or business data).
- Do **not** mention code, file paths, file links, function or component names, database tables/columns, CSS/styling terms, commands, test counts, or build logs unless the user explicitly asks for technical details.
- Keep responses short, clear, and focused on what the user will see or can do next.
