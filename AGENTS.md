# PrestaShop Central Manager — Agent instructions

## Context at the start of each task
Read this file, `docs/PROJECT_CONTEXT.md`, `README.md` and GitHub Issue #1 before editing. Inspect the current branches and pull requests and reuse the prepared Cloud environment.

## Architecture
- Backend: Symfony (maintained release), Doctrine ORM and Migrations, Symfony Security, Messenger and Scheduler.
- Frontend: Vue 3 and Tailwind CSS.
- Database: MySQL or MariaDB.
- Tests: PHPUnit and integration tests.
- PHP module connector installed per PrestaShop shop, with adapters for versions 1.7, 8 and 9, verified individually.
- Use outbound HTTPS polling for connector jobs; no mandatory Plesk, cPanel or SSH dependency.
- Never introduce Laravel.

## Phase 1 deliverable
Build a reproducible local Symfony application with authentication, tenant-scoped clients and shops, dashboard with clearly labeled mock data, activity log and shop connection status. Build an installable PrestaShop connector supporting secure pairing, credential revocation, health reporting, PrestaShop/PHP version reporting and installed-module inventory. Validate with a pilot shop when access is provided.

## Security and constraints
No real module upgrades in phase 1. Never change production shops without explicit authorization. Never commit credentials. Authenticate and authorize every API request, isolate tenant data, audit sensitive actions, and never execute arbitrary commands from remote requests. Use short-lived or revocable credentials and avoid storing raw secrets. Implement safe retry/idempotency and timeouts for connector requests.

For browser-based panel installation, require HTTPS and an authenticated directory user supplied by the web server before allowing creation of the first administrator. Use cPanel Directory Privacy or the equivalent hosting control. The installer closes after activation.

## Workflow
Implement in small reviewed increments with tests and documentation. Record actual test outcomes, blockers and unresolved compatibility issues. Do not claim a real shop integration is verified until it has been tested. Prefer a feature branch and pull request for implementation.

## Acceptance
Symfony app starts locally; authentication and tenant isolation work; clients and shops can be managed; dashboard works; connector installs on a supported pilot; secure pairing and inventory are visible in the dashboard; relevant tests pass; installation and architecture docs are included.
