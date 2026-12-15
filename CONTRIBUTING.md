# Contributing

Contributions are welcome. Please follow these guidelines.

## Setup

```bash
git clone https://github.com/fridzema/laravel-exact.git
cd laravel-exact
composer install
```

## Running checks locally

| Command | What it runs |
|---|---|
| `composer test` | Pest test suite |
| `composer test-coverage` | Tests with coverage report |
| `composer mutate` | Mutation tests via pest-plugin-mutate |
| `composer analyse` | PHPStan level 10 + strict-rules |
| `composer format` | Pint code style |

All checks except `mutate` must pass before opening a PR. CI also runs:
- Coverage gate (≥ 100%)
- Mutation testing gate (≥ 75% MSI)
- Security audit (`composer audit --no-dev`)

The integration tests need Redis and Postgres: `composer test:integration`. `composer test` leaves them out.

## Trying a real connection

Copy `workbench/.env.example` to `workbench/.env` and fill in a **test** Exact app. Then run:

```bash
vendor/bin/testbench migrate
vendor/bin/testbench serve
```

The workbench opens the connect route without a login. It is for local use only.

## Pull requests

- Base branch: `main`
- One logical change per PR
- Add or update tests for any changed behaviour
- Follow [Conventional Commits](https://www.conventionalcommits.org/) for commit messages: `type(scope): description`

Common types: `feat`, `fix`, `refactor`, `test`, `docs`, `chore`

## Reporting issues

Open an issue on GitHub with a minimal reproduction case and the Laravel/PHP versions in use.

## Releases

Releases are cut by hand; CI never commits.

1. Add a `## vX.Y.Z - YYYY-MM-DD` section to `CHANGELOG.md` on `main`.
2. Run the **Release** workflow with that version. It checks that exact commit (validate, audit, style, PHPStan, tests), tags it, verifies the tag, and publishes the changelog section as the release notes.
