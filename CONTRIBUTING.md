# Contributing to osticket-ai-bridge

Thank you for looking at this project. It is maintained by one person, so an answer can take a while.

## How to propose a change

1. Open an issue first and describe the problem. For a small correction, such as a typing mistake, a pull request is enough.
2. Create a branch from `main` with a short name, for example `fix/empty-subject`.
3. Write a test that fails without your change, then the code.
4. Run the checks below.
5. Open one pull request for one change. Say what you tested and what you did not test.

**Security problems never go into an issue:** see [SECURITY.md](SECURITY.md).

**Never commit** secrets, real customer data, `.env` files or database files. Tests use made-up data only.

## Licence of contributions

By opening a pull request you offer your contribution under the licence of this repository. Sign off each commit
(`git commit -s`) to confirm the [Developer Certificate of Origin](https://developercertificate.org/): you may submit this code,
and your employer or others with rights to it agree. Check generated code for copied parts before you submit it.

## Licence boundary

GPL-2.0 only. Never copy code from the MIT core or the adapters, and never add Python.

## Checks

```bash
bash tests/release_test.sh
bash tests/workflow_test.sh
bash tests/threats_test.sh
bash tests/docs_test.sh
bash scripts/check_php_safety.sh
php tests/unit/run.php        # needs PHP on your computer
```

CI runs the unit tests and `php -l` on PHP 8.1, 8.2, 8.3 and 8.4. Without PHP on your computer
`bash tests/unit_test.sh` runs the unit tests in Docker.

All of these in one command, with [support-agent-core](https://github.com/JMartynov/support-agent-core) next to this folder and
its environment active: `python -m saf_testkit.check`.

The tests on a real osTicket are in
[adapter-osticket](https://github.com/JMartynov/adapter-osticket): `python docker/stand.py bridge <version>`.

[pre-commit](https://pre-commit.com) runs the quick checks before each commit. Install it as
its page describes, then once in this folder:

```bash
pre-commit install
```

## Review

- **A small change:** one independent review, and one check of the corrections.
- **A change to writing, sending, access rights or deletion:** review in rounds, until a round finds nothing.
- The same kind of mistake is found twice: look for all other places of this kind before the next round.
- A finding is still disputed after two rounds: the maintainer decides.

## Updates of actions, images and packages

GitHub proposes newer versions of the pinned actions once a month. Such a proposal is only a hint: the maintainer reads what
changed, makes the change in an own commit and closes the proposal.

How to release: [maintaining.md](https://github.com/JMartynov/support-agent-core/blob/main/docs/maintaining.md).

**Look for newer versions by hand before each release**, because nothing reports them: the gitleaks image in the workflow, the
hooks in `.pre-commit-config.yaml` and the PHP versions that osTicket supports.
