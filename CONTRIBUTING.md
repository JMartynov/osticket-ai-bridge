# Contributing to osticket-ai-bridge

- One ticket = one branch `feat/T-XX-<slug>` = one pull request; stay inside the ticket's allowed paths.
- Write the failing tests first (see the ticket's TC table), then the code.
- Install the hooks once: `pre-commit install`.
- Never commit secrets, real customer data, `.env` files or database files.
- Every pull request gets one independent review and at most one check of the
  difference, then a human decides.
- While you work, run only the tests that your change affects: the scripts under "Checks".

## Licence boundary

GPL-2.0 only. Never copy code from the MIT core or the adapters, and never add Python.

## Checks

```bash
bash tests/release_test.sh
bash scripts/check_php_safety.sh
```

`php -l` runs in CI on PHP 8.2, 8.3 and 8.4 (EC-02-04: PHP is not required on the development host).
