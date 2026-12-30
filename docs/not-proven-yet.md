# Not proven yet

The main points that nobody has tried so far, as of 2026-12-30. "Tested" in the other documents never covers these points. Who settles a
point removes it here and writes the result with its date into the document of the function.

**Maintainer** is the owner of this repository. **Administrator** is the person who runs an installation. No calendar dates
are set; "by when" names the event before which a point has to be settled.

| What | Who | By when |
| --- | --- | --- |
| Use in a real helpdesk. All tests used new installations of the four osTicket versions in Docker, with made-up tickets | Administrator, with the maintainer | Before the first real customer |
| osTicket with other plugins, other languages, more or fewer PHP modules, or a MySQL database. The test installations use MariaDB | Administrator, on a copy of the helpdesk | Before the plugin is installed in the real helpdesk |
| Real mail delivery of a customer reply: the test installations catch every mail | Administrator | Before replies to real customers |
| Speed and load on a large helpdesk | Administrator, on a copy of the helpdesk | Before the first real customer |
| The automatic checks on GitHub: none has run there yet ([core #45](https://github.com/JMartynov/support-agent-core/issues/45)) | Maintainer | When GitHub Actions is switched on |
| Special characters in notes typed in the staff panel, in e-mails and in tables converted to `utf8mb4` ([measured so far](correlation-id-note.md)) | Maintainer | Before the first real customer |
| Whether each test in the [list of threats](threats.md) fails when its protection is removed | Maintainer | Before the first real customer |
