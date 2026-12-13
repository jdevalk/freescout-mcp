# Contributing to FreeScout MCP

Use [GitHub Issues](https://github.com/jdevalk/freescout-mcp/issues) for bugs and feature requests. For bugs, include the FreeScout and MCP module versions and describe what you expected to happen.

For a pull request, summarize the change and explain how you tested it.

Report vulnerabilities privately using the instructions in [SECURITY.md](SECURITY.md).

## Lint checks

GitHub Actions runs PHP syntax checks, PHPCS, PHPStan, Ruff, and actionlint. PHPCS checks the module's PHP coding standards. PHPStan runs at level 0 and reads symbols from the same pinned FreeScout release as the integration test. PHPCS and PHPStan skip Blade templates because they contain Blade syntax.

To run the checks locally with the tools installed:

```sh
git ls-files -z '*.php' ':!*blade.php' | xargs -0 phpcs
ruff check --select E4,E7,E9,F,I tests
actionlint
```

For PHPStan, check out FreeScout 1.8.252 into `.freescout` and run:

```sh
git ls-files -z '*.php' ':!*blade.php' ':(exclude).github/phpstan/*' |
  xargs -0 phpstan analyse --memory-limit=512M --no-progress
```
