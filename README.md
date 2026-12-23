# Project Reporter

Version 0.1.12 runs npm checks alongside the Composer dry run and audit. Each command keeps its own timeout. After a successful online check, the reporter prefers cached npm metadata for up to 15 minutes. Newly published versions may appear after that interval. Changes to package.json, package-lock.json, the project or user .npmrc, or reported Node/npm versions trigger revalidation. A per-project marker in ~/.cache/project-reporter stores the input fingerprint. The isolated lock comparison reuses metadata fetched by the dry run.

A framework-independent PHP CLI and library for sending a Composer and npm dependency inventory to a Project Dashboard endpoint.

Version 0.1.11 advertises protocol 2 and supported Composer and npm checks. A 422 response from an older dashboard triggers a retry without the optional component metadata.

Since 0.1.8 the reporter reports the exact Node.js and npm versions for projects with an npm lockfile. It runs `node --version` and `npm --version` in the project directory using its own PATH. If either probe fails, the dashboard can still use the server inventory. No executable paths are transmitted.

## Install

Requires PHP 8.1+ and ext-curl. For Yii 2, use the [console extension](https://github.com/uniquexor/yii2-project-reporter) instead. Install [Project Reporter from Packagist](https://packagist.org/packages/uniquexor/project-reporter) in the consuming project.

```sh
composer require uniquexor/project-reporter
```

## Run

Run from the project root. Provide `PROJECT_REPORTER_URL` (the complete HTTPS URL including the project ID) and `PROJECT_REPORTER_TOKEN` (the raw 64-character hexadecimal token without the Bearer prefix) through the process environment. The standalone command does not load .env files. Keep the token out of command arguments, logs and version control.

```sh
vendor/bin/project-reporter preview
vendor/bin/project-reporter status
vendor/bin/project-reporter test
vendor/bin/project-reporter send
```

- **preview** prints the inventory locally without credentials. Review private package names and version constraints before enabling transmission.
- **status** validates local settings and prints package counts without a network request.
- **test** posts the inventory with `validate_only: true` and expects `{"validated":true}`. No report is stored by a compatible dashboard.
- **send** queues a refresh when configured, otherwise it runs checks and posts the inventory immediately. Each successful submission replaces the previous snapshot.

Commands exit with 0 on success and 1 on error. Use cron, Task Scheduler or a deployment job to run send. The HTTP client disables redirects and retries once on transport errors and HTTP 502, 503 or 504. For a trusted local test environment only, `PROJECT_REPORTER_ALLOW_HTTP=1` permits cleartext HTTP, which exposes the token on the network.

## Background checks

Set `PROJECT_REPORTER_QUEUE` to an existing private writable directory outside the web root, unique to this project. Schedule the same command with `PROJECT_REPORTER_WORKER=1` under the same account on the project host. Only the worker should have that flag. For example, run the following every minute from the project directory with the usual environment:

```sh
PROJECT_REPORTER_WORKER=1 php yii reporter/send
# For standalone projects use the following command instead.
PROJECT_REPORTER_WORKER=1 vendor/bin/project-reporter send
```

In this mode success from a normal `send` confirms queueing only. The worker reads the current lock files, runs checks and submits the report. Repeated requests coalesce into one pending refresh. Failed submissions and requests made during processing stay pending for the next run. Monitor the worker logs. The queue contains a random marker and locks only. Without a worker, queued reports will never reach the dashboard.

## Scope and payload

Version 0.1.7 adds runtime identifiers to the environment. The PHP CLI identifier is the first 24 hexadecimal characters of SHA-256 over the kind, canonical binary path and loaded ini path separated by newlines. Node and Composer use the first matching executable in PATH and an empty ini path. Only identifiers are sent. The dashboard can match these to the linked server inventory. Web PHP must be selected independently. A 422 response triggers a compatibility retry without these identifiers.

Reads composer.lock with composer.json and/or npm package-lock.json v2/v3 with package.json in the same directory. This is a snapshot of locked dependencies, including development packages. Actual deployed versions may differ. Linked npm workspaces are skipped. Multiple versions of the same npm package are retained.

Upgrade the dashboard first. The worker or synchronous `send` runs local update checks and a Composer lock audit. Run these in a trusted project with the same PHP, extensions, Node.js, npm, registry access and PATH as normal updates. The CLI needs proc_open. Composer plugins and project scripts are disabled. Each command has a 180 second timeout. Since 0.1.3, `test` only validates the inventory and endpoint. The offline `preview` and `status` commands also skip these checks.

- With `node_modules`, the reporter runs `npm update --dry-run --json` and matches proposed changes by installed name and version. It reads the JSON `change` list first, then tries the text lines preceding the summary if the list is missing or incomplete. The number of parsed changes must match `changed`. Keep installed dependencies in sync with the lock file.
- If `node_modules` is missing or a successful dry run returns an unrecognized result, the reporter copies `package.json`, `package-lock.json` and the optional project `.npmrc` into a private temporary directory. It runs `npm update --package-lock-only` there, including dev dependencies, compares versions by package name and installation path, then removes the copies. This requires writable temporary storage. It does not install project dependencies or modify the original lock file. The result describes the locked dependency tree. Local paths and workspace packages outside the copied files may not resolve. A failed dry run still reports its error immediately.

Both npm checks use `--engine-strict` and `--ignore-scripts`. Use the same Node.js and npm versions as the build when possible.

When a dry run cannot be parsed, the CLI explains why and reports the outcome of the lock comparison. The optional `npm_diagnostic` object contains only reason codes and, for `count_mismatch`, the reported and parsed counts. A successful fallback retains this diagnostic alongside the candidates. If an older dashboard responds with HTTP 422, the reporter retries without the diagnostic.

For `EBADENGINE`, check the running and required versions printed by `send`. Select compatible versions in the shell or scheduled worker that runs the reporter. Verify with `node -v` and `npm -v`, then rerun `send`. Only the reason `engine_mismatch` goes to the dashboard. If it rejects the report with HTTP 422, the reporter retries with `command_failed` for compatibility.

An optional `candidate` contains the proposed upgrade or null when no upgrade was proposed. Missing means the check was unavailable or its output was not recognized. The optional `composer_audit` array contains Packagist advisory IDs. No command output is uploaded. Run `send` regularly to refresh these results.

Starting with 0.1.5, failed update checks include an optional `plan_errors` object keyed by package manager. For example, `{"npm":"timeout"}` indicates that the npm command exceeded the time limit. Only reason codes are sent. Older dashboards may reject reports containing this field.

```json
{
    "schema_version": 1,
    "reporter_version": "0.1.6",
    "environment": { "php": "8.2.0" },
    "composer": [
        { "name": "example/library", "version": "1.2.1", "constraint": "^1.2", "dev": false, "direct": true }
    ]
}
```

If either the manifest or its lock file is missing, the CLI reports that package manager as `not configured` and omits its group. The dashboard displays `N/A` for the omitted group. At least one complete pair is required. Invalid input in a complete pair, more than 5000 entries per group or more than 1 MiB per submission causes a failure. The client omits source URLs, integrity hashes and paths. Unsupported constraint strings are represented as null. Update and vulnerability analysis belongs to the receiver.

Composer branch versions such as `dev-main` and `7.4.x-dev` include an optional `reference` with the full hexadecimal commit ID from `source.reference` or `dist.reference`. The `dev` flag still indicates a development dependency. Upgrade the dashboard before sending these reports. Older dashboards reject the extra field.

## PHP API

```php
use Uniquexor\ProjectReporter\Inventory;
use Uniquexor\ProjectReporter\Reporter;
use Uniquexor\ProjectReporter\UpdatePlan;

$inventory = Inventory::collect( __DIR__ );
$inventory = UpdatePlan::collect( __DIR__, $inventory );
Reporter::fromEnvironment()->send( $inventory );
```

For local tests run `composer install` and `composer test` from this repository.
