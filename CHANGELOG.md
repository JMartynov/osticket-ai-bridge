# Changelog

## 1.2.0 (not released yet)

The first public version, tested on local stands with osTicket 1.16.6, 1.17.9, 1.18.1 and 1.18.5 and PHP 8.1 to 8.4.

- Reading: tickets, threads, events, FAQ articles, canned responses and access rules per department.
- Finding and counting the tickets that the bot account may see.
- Writing: internal notes. Customer replies and field changes that a person approved are off after installation.
- `auto_kind` names the kind of an automatic message; `fields_omitted` counts filled form fields that are not sent; a long
  message whose file is missing is marked as cut.
- Releases: the syntax check and the unit tests run before the archive is built, and a job of its own, without the
  repository's scripts, makes the draft.
