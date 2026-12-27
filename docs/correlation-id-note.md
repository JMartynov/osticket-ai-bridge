# What osTicket does with the text of an internal note

_Result of T-07 (TC-07-08), measured on 2026-12-23 on the Docker stands of
[adapter-osticket](https://github.com/JMartynov/adapter-osticket/tree/main/docker) with osTicket 1.18.5, 1.17.9, 1.18.1 and
1.16.6, unmodified, on MariaDB. Script: [note_probe.php](../tests/stand/note_probe.php). Notes were written with
`Ticket::postNote()`. The places for the id were tested with and without a signed-in agent, with the same result. 1.17.9 behaves exactly like 1.18.5, and
1.16.6 exactly like 1.18.1._

## Result

1. **Correlation id:** write it as a **visible line `[ref:<id>]` at the end of the note**. This works in all four versions.
2. **Text:** write notes as a text body, escaped once:
   `new TextThreadEntryBody(htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8'))`.
   It is the only way tested that shows `<server name>`, tags, entities, tabs and double spaces unchanged in all versions.
3. Some characters are lost whatever we do (below). The bridge must compare and report this (`text_changed`).

## Where a correlation id survives

| Place | 1.18.5, 1.17.9 | 1.18.1, 1.16.6 | Seen by staff |
| --- | --- | --- | --- |
| HTML comment `<!-- ref:… -->` | **removed** | **removed** | – |
| `<span data-saf-ref="…">` | **removed** | kept | no |
| `[ref:…]` in an HTML note | kept | kept | yes |
| `[ref:…]` in a text note | kept | kept | yes |
| Title of the note | kept | kept | yes |
| Column `source` of the entry | kept | kept | not in title or text |

Title and `source` are alternatives if the line in the text is not wanted. `source` is meant for the channel (web, e-mail,
API) and holds 32 characters, so using it for an id would be a misuse; whether other parts of osTicket react to it was not tested.
If an agent edits a note, osTicket writes a new entry and hides the old one. The id then stays only if the agent leaves
the line in the text.

## How exactly the text is kept

| Text | Text body, escaped once | Text body, raw | HTML body, escaped once |
| --- | --- | --- | --- |
| `<server name>`, `<your-host>` | **exact** | `</server>` is added at the end | words disappear |
| `&lt;b&gt;` typed by a person | **exact** | shown as `<b>` | changed |
| `<script>`, `<!-- -->` as text | **exact** | exact | removed |
| Tab, two spaces, line breaks | **exact** | exact | changed |
| One empty line | **exact** | exact | changed |
| Several empty lines; empty lines at start or end | reduced to one; removed | same | changed |
| `Grüße, Привет, 你好, €, №, …, »` | **exact** | exact | exact |

An HTML body needs a different number of escapes in each version (twice in 1.18.1 and 1.16.6, three times in 1.18.5 and 1.17.9)
and still changes white space. We do not use it.

## Characters that osTicket removes or replaces

| Characters | Effect |
| --- | --- |
| Most emoji, such as 😀; `✔` | removed |
| `©`, `®`, `«` | removed (everything from U+00A9 to U+00AE) |
| `°` | removed in 1.18.5 and 1.17.9, kept in 1.18.1 and 1.16.6: "25 °C" becomes "25 C" |
| Newer emoji such as 🫠, rare characters above U+FFFF | become `????` |

The text after such a character is **not** cut off, so an id at the end survives. A numeric reference (`&#176;`) does not help in
a text body. The cause is the 3-byte character set of osTicket's tables (`utf8mb3`) and its own emoji filter. The bridge should
replace these characters before writing, for example `°` by "degrees" [proposed], and report what it changed.

## Long notes

The column holds 65,535 bytes. A longer text is stored as an internal file and the column stays empty; osTicket's classes still
return the full text. A search for the id with SQL `LIKE` in the column therefore **misses long notes**: keep notes below that
size or search through the title as well. Above 250,000 bytes osTicket appends "... (truncated)" even if nothing was cut.

## What changes the ticket

| Action | `updated` | `lastupdate` |
| --- | --- | --- |
| Internal note | **no** | **no** |
| Reply by staff | yes | no |
| Message from the customer | yes | yes |
| An agent only opens the ticket (lock "on view") | **yes** | no |

So `updated` is neither a usable cursor nor a usable version number.

## Times

osTicket stores local time of the database server without a zone. `Misc::db2gmtime()` was right with the server in UTC and in
Europe/Berlin. It was wrong by one hour when the database had a global `time_zone` other than the system's zone (tested on 1.18.5
only), because osTicket sets its own connection to the system's zone but reads the global setting. The bridge should let the
database convert, for example with `UNIX_TIMESTAMP(created)`.

## Not tested

Notes typed in the staff panel, MySQL instead of MariaDB, tables converted to `utf8mb4` by an administrator, and e-mails with these
characters.
