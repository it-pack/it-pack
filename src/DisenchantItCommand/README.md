# DisenchantIt Command

This package contains the in-progress command and console foundation for
DisenchantIt. It is not yet a functioning scanner or fixer and is not ready for
production use. The command names `detect`, `check`, `fix`, `config:validate` and
`config:explain` currently dispatch placeholder handlers that return an error;
they do not read, analyze or change target files. Configuration resolution,
discovery, reporting, planning and rewriting are future implementation phases.

Phase 2 currently provides an isolated bounded JSON decoder with JSON Schema validation
and an injected discovery policy for testing. Duplicate JSON object keys use PHP's
last-key-wins behavior. Symfony Finder is the selected traversal dependency; the filesystem
adapter using it is not implemented yet. The provisional
configuration resolver does not load configuration files, and its point-in-time pathname
probe is not a secure discovery guarantee. All executable commands, including
`config:validate` and `config:explain`, continue to fail closed. Filesystem integration
and end-to-end validation are required before they can be enabled.

The provisional programmatic contracts in `src/Command/` register individual
handlers with CommandIt's registry and accept injected use cases without constructing
Symfony. The console projects registered definitions onto the same command bus.
Requests, results, diagnostic codes and limits are not yet stable public contracts.
The SDK factory accepts an optional execution recorder; without one the SDK supplies
its no-op recorder. Full optional RunIt integration is not yet implemented.

Install the package as a development dependency:

```sh
composer require --dev it-pack/disenchant-it-command
```

It is intended for trusted development checkouts and CI, not deployment to production;
it is not a filesystem sandbox. Run untrusted contributions in an isolated environment
with appropriately restricted credentials.

The package requires PHP 8.5 or later and Symfony Console. Local monorepo development
uses Composer path repositories; those are not a publication or release strategy.
The command package has not yet been published; the installation command applies once
it is available from a configured Composer repository.
After installing development dependencies, the executable can display help and version:

```sh
php bin/disenchant --help
php bin/disenchant --version
```

The planned process status categories are 0 for success, 1 for proposed changes in
check or dry-run, 2 for invalid usage or configuration, 3 for processing or output
failure, and 130 for interruption. Actual capability and verification status are
tracked in [`DisenchantIt/docs/CLI_TODOS.md`](https://github.com/it-pack/disenchant-it/blob/main/docs/CLI_TODOS.md);
the broader design is in [`DisenchantIt/docs/CLI_PLAN.md`](https://github.com/it-pack/disenchant-it/blob/main/docs/CLI_PLAN.md).
