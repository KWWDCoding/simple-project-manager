# Simple Project Manager

A lightweight, self-hosted project manager for managing content schedules across teams and companies. Built with vanilla PHP and JavaScript — no frameworks, no build step.

## Features

### Views
- **Board (Kanban)** — Drag-and-drop cards between status columns, per project type (plus an "All" tab that follows the main status order)
- **Table** — Sortable spreadsheet-style list with inline editing
- **Calendar** — Monthly view with drag-and-drop scheduling and an unscheduled tray
- **Archive** — Hide finished projects from the working views instead of deleting them; browse and restore them anytime

### Project Management
- Create and track projects with titles, notes, publication dates, and status
- Organize by company and project type (e.g. "Print Ad", "Digital Campaign", "Social Post")
- Split projects into individual **Parts** with their own scheduled dates
- Bulk-add parts and auto-generate date sequences
- **Auto-finalization** — once a project's live date (or all of its part dates) have passed, it is moved automatically to the final status of its project type, and every move is recorded in the Activity log
- **Date-driven completion** — a project counts as completed when its dates have passed (not by a manual status), which powers the completion badges and the hide-completed filter
- **Archive** — archive a project from the editor or from its board card; it keeps its current status, leaves the Board/Table/Calendar, and can be restored from the Archive view (editing a future date restores it automatically)
- Customizable terminology — rename "Project", "Part", "Company", "Type", "Status", view labels, entity types, track kinds, and catalogs to match your workflow

### Sponsors & Contributors
- Track sponsors, contributors, vendors, and any other entity type with contacts, emails, notes, and per-type tracking sections
- **User-defined entity types** — create your own types from the Admin panel, each with a singular/plural name, a category (Fee Paying or General), and its own set of fee fields (free-text values shown per entity)
- **Track Kinds** — each entity type decides which tracking sections its records use (the default "Order History" and "Articles" sections are just seeded kinds). Kinds have their own singular/plural names and configurable fields (date, text, textarea, URL, number, select, catalog)
- **Catalogs** — shared option lists that feed select/catalog fields; options can be scoped to specific entity types
- Records created from a project are linked back to it — updates to the project's title, notes, or dates flow through to the sponsor record, and fields can be auto-filled from the linked project (read-only on the form)

### Scheduling
- Assign planned publication dates to projects and parts
- Drag unscheduled items onto the calendar
- Hide completed projects from view (completion is decided by the project's own dates)
- Auto-finalize projects onto their type's final status once their dates have passed
- Per-user setting for default days between parts

### Collaboration
- Built-in messaging between users
- Unread message notifications
- Activity log tracking all changes across the system

### Administration
- Browser-based install wizard — no command line needed
- Manage users, companies, project types, statuses (drag-to-reorder), sponsor statuses, terminology, entity types, track kinds, catalogs, and mail settings from the Admin panel
- Full Activity log of every change across the system
- In-app backup, update notifications, and one-click upgrade that also applies pending database migrations
- Assign company access per user — control who sees what

### Customization
- Dark mode with system preference detection
- Custom keyboard shortcut for quick project creation
- Configurable status pipelines per project type

## Role System

| Role | Access |
|------|--------|
| **Super Admin** | Full access to all companies, all users, all settings. Cannot be restricted. |
| **Admin** | Manages assigned companies. Can create/edit users (Editor/Viewer only). |
| **Editor** | Can create, edit, and update projects within assigned companies. |
| **Viewer** | Read-only access to assigned companies. Cannot modify any data. |

Company assignments are managed by Super Admins. Users only see projects belonging to companies they've been granted access to.

## Server Requirements

- **PHP** 7.4 or later
- **MySQL** 5.7 or later (or MariaDB 10.2+)
- **Apache** with `mod_rewrite` enabled
- PHP extensions: `pdo`, `pdo_mysql`, `session`

## Installation

1. Upload all files to your web server (e.g. `public_html/simple-project-manager/`)
2. Ensure the web server can write to the project root (for `.htaccess` and `api/user_config.php` generation)
3. Navigate to `https://yourdomain.com/simple-project-manager/install.php` in your browser
4. Follow the 6-step wizard:
   - **Step 1** — Enter database credentials
   - **Step 2** — Create database tables
   - **Step 3** — Seed default data (statuses, types, terminology)
   - **Step 4** — Configure SMTP email (optional, can be skipped)
   - **Step 5** — Create your Super Admin account
   - **Step 6** — Finalize installation
5. Log in with your new admin credentials
6. Delete `install.php` for security (optional but recommended)

The install script generates `api/user_config.php` with your database and SMTP settings, and configures `.htaccess` for URL routing.

> **Updating an existing installation?** Upload the new files over your existing install — your `api/user_config.php` and `.htaccess` are never overwritten. Then run `migrate.php` (or use the in-app upgrade) to apply any pending database migrations.

## How to Update

### In-App Notifications (Super Admin)
Super Admins receive automatic update notifications on login. The system checks the GitHub releases page and displays a system message in the Messages tab when a new version is available.

### Watch for Releases
To receive email notifications when new versions are released, **Watch** the repository on GitHub:
1. Go to [https://github.com/KWWDCoding/simple-project-manager](https://github.com/KWWDCoding/simple-project-manager)
2. Click **Watch** and select **Releases**

### Manual Update Steps
1. Back up your database and files
2. Download the latest release from GitHub
3. Upload the new files over your existing installation (your `api/user_config.php` and `.htaccess` will not be overwritten)
4. Run `migrate.php` in your browser to apply any pending database migrations (release notes will tell you when this is needed)
5. Log in and verify everything works

### Disable Update Notifications
If you prefer not to receive update notifications, go to **Admin > Updates** and check **Disable update notifications on login**.

## Tech Stack

- **Backend** — Vanilla PHP with PDO
- **Frontend** — Vanilla JavaScript (ES6+), no frameworks
- **Database** — MySQL / MariaDB
- **Email** — PHPMailer (bundled)
- **Drag & Drop** — SortableJS
- **Server** — Apache with mod_rewrite

## Project Structure

```
├── index.php              # Entry point — routes API requests, serves SPA
├── install.php            # Browser-based install wizard
├── migrate.php            # Web runner that applies pending DB migrations
├── upgrade.php            # Standalone upgrade script (backup + migrate)
├── VERSION                # Current version number
├── migrations/            # SQL migration files, applied via migrate.php / upgrade.php
├── api/                   # PHP API endpoints
│   ├── config.php         # App defaults (DB + SMTP), overridden by user_config.php
│   ├── user_config.php    # Your DB + SMTP settings (generated by installer, git-ignored)
│   ├── version.php        # Defines APP_VERSION constant
│   ├── auth.php           # Authentication
│   ├── projects.php       # Project CRUD (incl. archive/restore and auto-finalize)
│   ├── users.php          # User management
│   ├── companies.php      # Company management
│   ├── statuses.php       # Status definitions
│   ├── types.php          # Project type definitions
│   ├── entity_types.php   # Sponsor/contributor entity type definitions
│   ├── track_kinds.php    # Reusable tracking sections (fields, project sync)
│   ├── catalogs.php       # Shared option lists for select/catalog fields
│   ├── type_statuses.php  # Type-to-status pipeline mappings
│   ├── update_check.php   # Checks GitHub for new releases
│   ├── system_message.php # System message helper
│   ├── messages.php       # User messaging
│   ├── user_preferences.php # Per-user settings
│   ├── migrations.php     # Migration runner class (used by migrate.php / upgrade.php)
│   └── ...
└── public/                # Frontend assets (served directly)
    ├── index.html         # SPA shell
    ├── css/style.css      # Stylesheet
    ├── js/
    │   ├── app.js         # Main application
    │   ├── api.js         # API client
    │   ├── kanban.js      # Board view
    │   ├── table.js       # Table view
    │   ├── calendar.js    # Calendar view
    │   ├── sponsors.js    # Sponsors / contributors view
    │   └── archive.js     # Archive view
    └── inc/PHPMailer/     # Email library (bundled)
```

## License

This project is licensed under the GNU General Public License v3.0 — see the [LICENSE](LICENSE) file for details.

## Questions And Help

If you have any questions, suggestions or issues please use our [dedicated support forum](https://support.kwwdcoding.com/d/18-what-is-simple-project-manager-installation-usage). You can post bugs here on the repo's issue tracker but you might get a faster response via the forums.

## Support Katy

☕ Building these tools does take time so if you'd like to financially support me you can do so on Ko-Fi

<a href='https://ko-fi.com/W7W61F06CS' target='_blank'><img height='36' style='border:0px;height:36px;' src='https://storage.ko-fi.com/cdn/kofi4.png?v=6' border='0' alt='Buy Me a Coffee at ko-fi.com' /></a>

👍 Can't support me financially? That's fine, I know times are hard. But if you'd consider sharing this tool on your socials that would be fantastic!

⭐ You can also star the project which will help increase visibility and show appreciation of my work!

---
*Developed with ❤️ by [KWWDCoding](https://www.kwwdcoding.com)*
