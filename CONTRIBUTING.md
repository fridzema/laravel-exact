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
| `php .github/scripts/check-docs.php` | Links and PHP examples in the Markdown files |

The integration tests need Redis and Postgres: `composer test:integration`. `composer test` leaves them out.

## What CI checks

Every pull request and every push to `main` runs [the CI workflow](.github/workflows/ci.yml). It also runs every Monday, because the package ships no lock file: a new Laravel or picqer release can break an install without a commit here.

| Job | What must pass |
|---|---|
| Style, static analysis and audit | `composer validate --strict`, Pint, PHPStan, `composer audit --no-dev` |
| Documentation | Every relative link and heading anchor resolves; every PHP example parses on PHP 8.3 |
| Workflow lint | actionlint and zizmor on `.github/` |
| Tests | PHP 8.3 to 8.6 with Laravel 12 and 13, lowest and latest dependencies |
| Coverage and mutation | Line coverage of at least 97.5% and a mutation score of at least 75%, without the integration suite |
| Integration | The integration suite against Redis 7 and Postgres 17 |
| Fresh install | Installing the package into new Laravel 12 and 13 apps |

The **CI passed** job fails when any of these fail. It is the one check to require on `main`.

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
2. Run the **Release** workflow with that version. It runs the full CI workflow on that exact commit, tags it, verifies the tag, and publishes the changelog section as the release notes.
