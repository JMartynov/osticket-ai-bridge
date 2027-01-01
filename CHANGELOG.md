# Changelog

## 1.3.0 (not released yet)

The first public version, tested on local stands with osTicket 1.16.6, 1.17.9, 1.18.1 and 1.18.5 and PHP 8.1 to 8.4.

- `docs/errors.md` explains every message and what helps; the README names use cases and how to report an error.
- Documentation for installing, trying, setting and understanding the plugin, with an example for each address. A test
  compares it with the source.
- Reading: tickets, threads, events, FAQ articles, canned responses and access rules per department.
- Finding and counting the tickets that the bot account may see.
- Writing: internal notes. Customer replies and field changes that a person approved are off after installation.
- `auto_kind` names the kind of an automatic message; `fields_omitted` counts filled form fields that are not sent; a long
  message whose file is missing is marked as cut.
- Contract 1.3: articles, canned responses, subjects and form fields say when their end is missing. osTicket itself loses
  the end of such a text above 65,535 bytes without an error.
- `/health` counts the public and the internal FAQ articles.
- `installer/setup.php check` warns if the FAQ is empty or has no public article, and if this osTicket can send e-mail.
- `installer/setup.php` installs the plugin with one command, checks everything before the first change, and removes it again.
- Releases: the syntax check and the unit tests run before the archive is built, and a job of its own, without the
  repository's scripts, makes the draft.
