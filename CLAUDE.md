# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Apptravaux is a Symfony 7.3 application for managing work interventions ("travaux") and drains ("avaloirs"). The application is built with a modular architecture using Symfony bundles.

## Technology Stack

- **PHP**: 8.2+
- **Framework**: Symfony 7.3
- **Database**: MariaDB 10.11
- **ORM**: Doctrine ORM 3.5
- **Frontend**: Symfony AssetMapper with Stimulus/Turbo
- **Search**: Meilisearch
- **PDF Generation**: wkhtmltopdf via KnpSnappyBundle
- **Image Processing**: LiipImagineBundle
- **File Uploads**: VichUploaderBundle
- **Authentication**: LDAP integration

## Core Commands

### Development
```bash
# Install dependencies
composer install

# Clear cache
php bin/console cache:clear

# Run development server (if using Symfony CLI)
symfony serve

# View all available commands
php bin/console list
```

### Database
```bash
# Run migrations
php bin/console doctrine:migrations:migrate

# Generate a new migration
php bin/console make:migration

# Validate schema
php bin/console doctrine:schema:validate
```

### Testing
```bash
# Run all tests
php bin/phpunit

# Run specific test file
php bin/phpunit tests/path/to/TestFile.php

# Run tests with coverage (requires Xdebug)
php bin/phpunit --coverage-html var/coverage
```

### Application-Specific Commands
```bash
# Synchronize users from LDAP
php bin/console apptravaux:synchro

# Update Meilisearch index for avaloirs
php bin/console avaloir:meili

# Generate avaloir cache
php bin/console avaloir:cache

# Process avaloir reminders
php bin/console avaloir:rappel

# Finalize new avaloirs
php bin/console avaloir:finish
```

### Assets
```bash
# Install assets
php bin/console assets:install public

# Compile asset maps for production
php bin/console asset-map:compile
```

## Architecture

### Module Structure

The application uses a **multi-bundle modular architecture** with three main modules in `src/AcMarche/`:

1. **Travaux** (`src/AcMarche/Travaux/`) - Main work intervention management
2. **Avaloir** (`src/AcMarche/Avaloir/`) - Drain/sewer management
3. **Stock** (`src/AcMarche/Stock/`) - Inventory management

Each module follows Symfony bundle conventions:
- `src/` - PHP classes (Controllers, Entities, Services, etc.)
- `templates/` - Twig templates
- `config/` - Bundle-specific configuration
- `{ModuleName}Bundle.php` - Bundle class

### Key Directories

- **`src/AcMarche/Travaux/src/`** - Main module with subdirectories:
  - `Absence/` - Absence management
  - `Command/` - Console commands
  - `Controller/` - Web controllers
  - `Entity/` - Doctrine entities
  - `Form/` - Symfony forms
  - `Repository/` - Doctrine repositories
  - `Security/` - Authentication and authorization (includes LDAP integration)
  - `Service/` - Business logic services
  - `Export/` - Export functionality
  - `Planning/` - Planning features
  - `Imap/` - Email integration
  - `Spreadsheet/` - Excel/spreadsheet handling

- **`config/`** - Application configuration
- **`public/`** - Web root with uploaded files in subdirectories (`/files`, `/avaloirs`, `/items`)
- **`templates/`** - Global Twig templates
- **`translations/`** - Translation files

### Service Configuration

Services are auto-configured and auto-wired. The main service configuration is in:
- Global: `config/services.yaml`
- Module-specific: `src/AcMarche/Travaux/config/services.php`

All three modules (Travaux, Avaloir, Stock) are loaded and configured in `src/AcMarche/Travaux/config/services.php` with namespace-based auto-loading.

### Entity Mapping

Doctrine entities use PHP 8 attributes for mapping. Entity locations:
- Application entities: `src/Entity/` (if any)
- Travaux entities: `src/AcMarche/Travaux/src/Entity/`
- Avaloir entities: `src/AcMarche/Avaloir/src/Entity/`
- Stock entities: `src/AcMarche/Stock/src/Entity/`

### Autoloading Namespaces

```php
"App\\" => "src/App"
"AcMarche\\Travaux\\" => "src/AcMarche/Travaux/src"
"AcMarche\\Avaloir\\" => "src/AcMarche/Avaloir/src"
"AcMarche\\Stock\\" => "src/AcMarche/Stock/src"
```

## Key Features

### LDAP Integration
- LDAP authentication is configured via `LdapTravaux` service
- Connection parameters are environment-based (`LDAP_STAFF_URL`)
- User synchronization via `apptravaux:synchro` command

### File Uploads
File uploads use VichUploaderBundle with custom directory naming (`DirectoryNamer`):
- Avaloirs: `public/avaloirs/`
- Items: `public/items/`
- General files: `public/files/`

### Image Processing
LiipImagineBundle is configured for image transformations and thumbnails.

### Search
Meilisearch integration for avaloir searching. Update index with `avaloir:meili` command.

### Location Services
Reverse geocoding service for avaloirs using OpenStreetMap API (`OpenStreetMapReverse` implements `LocationReverseInterface`).

## Environment Variables

Key environment variables (see `.env` and `.env.local`):
- `DATABASE_URL` - MariaDB connection string
- `LDAP_STAFF_URL` - LDAP server URL
- `GOOGLE_KEY_API` - Google Maps API key
- `ELASTIC_HOST`, `ELASTIC_INDEX` - Elasticsearch configuration (if used)
- `AVALOIR_EMAIL` - Email recipient for avaloir notifications
- `WKHTMLTOPDF_PATH` - Path to wkhtmltopdf binary
- `MESSENGER_TRANSPORT_DSN` - Message queue configuration (Doctrine-based)

## Working with the Codebase

### Adding a New Feature
1. Identify the appropriate module (Travaux, Avaloir, or Stock)
2. Create entities in the module's `Entity/` directory
3. Generate migration: `php bin/console make:migration`
4. Create forms in the module's `Form/` directory
5. Implement controller in the module's `Controller/` directory
6. Add templates in the module's `templates/` directory
7. Services are auto-discovered if placed in the module's `Service/` directory

### Database Changes
- Always generate migrations rather than updating the schema directly
- Run migrations with `doctrine:migrations:migrate`
- Validate schema after changes: `doctrine:schema:validate`

### Code Style
- Follow Symfony best practices
- Use PHP 8.2+ features (attributes, constructor property promotion, etc.)
- Controllers should be thin; move business logic to services
- Use dependency injection via constructor autowiring