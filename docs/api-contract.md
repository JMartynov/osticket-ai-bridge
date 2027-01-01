# osticket-ai-bridge: HTTP/JSON contract, version 1

_Status: **settled for the code** after the independent review of 2026-12-23; owner decisions still open are
marked. The machine-readable form is
[openapi.yaml](openapi.yaml); the test-only part is [openapi-test.yaml](openapi-test.yaml). A test keeps the documents
in step. Why each endpoint exists: adapter-osticket, `docs/osticket-workflows.md`; experiments named E-… are listed there. The plugin in this repository (1.3.0) answers contract **1.3**; no version has been
released yet. Marks such as [contract 1.1] say since which contract a part exists._

Marks such as **(E-05)** name the experiment that confirmed a statement on 2026-12-23 on running, unmodified osTicket
1.18.5, 1.17.9, 1.18.1 and 1.16.6.

## 1. Scope

- One plugin for osTicket **1.16.6, 1.17.9, 1.18.1 and 1.18.5**, PHP 8.1 to 8.4, GPL-2.0. osTicket's code is not changed;
  the plugin adds no files outside its folder and no tables or columns.
- Its only client is `adapter-osticket`. It returns facts; decisions stay in the framework.
- **Never offered:** deleting, creating tickets or users, banning, merging, changing permissions, settings or articles.
- **Off after installation:** customer replies, applying field changes, everything under `/__test__/`.

## 2. Address

```text
https://<helpdesk>/api/ai-bridge/v1/<endpoint>            with osTicket's own rewrite rules
https://<helpdesk>/api/http.php/ai-bridge/v1/<endpoint>   always
```

Both are the same routes, added through osTicket's `api` signal; both work in all four versions (E-12). A change that
breaks clients gets a new number in the address. Within version 1 only optional fields, new endpoints and new
capabilities are added, so a client must ignore fields it does not know. An unknown field in a **request** is refused
with `VALIDATION_ERROR`.

If the plugin is disabled or removed, and for an address the bridge does not know, osTicket itself answers: `400` with
the text "URL not supported" (E-12). The bridge registers its own addresses for every method, so that a wrong method gets
`METHOD_NOT_ALLOWED`. An answer that is **not JSON with `ok`** did not come from the bridge, or not completely:

| Answer without `ok` | Meaning for the client |
| --- | --- |
| `429` with any body | The web server's limit: `RateLimitError` |
| `400` with "URL not supported" | Bridge not available; certainly nothing stored: `ValidationAdapterError` |
| After a write: **every other status**, also an HTML `400`, `401`, `403`, `404`, `408` or `410` | **Unknown outcome**: look it up, never repeat. PHP can fail after the note was stored, and a proxy or filter can replace the bridge's answer |
| After a read: `401` or `403` | `AuthError` |
| After a read: `5xx` | `TransientNetworkError` |
| After a read: every other status | `ValidationAdapterError` |

`401` and `403` are certain only as JSON with `ok: false` and `stored: "no"`: then the bridge itself refused before it did
anything. Without `ok` they come from the web server, a proxy or a filter, and some filters check the answer after PHP
has already run.

The routes also answer while osTicket is set to offline (E-12).

## 3. Settings

| Setting | Meaning | After installation |
| --- | --- | --- |
| `bot_staff_id` | Staff account in whose name the bridge reads and writes | empty: every endpoint except `/health` answers `FEATURE_DISABLED` |
| `reading_key`, `reading_key_next` | Key R and its successor during a change | empty: no request is accepted |
| `action_key`, `action_key_next` | Key A and its successor | empty |
| `allowed_ips` | Addresses and networks (CIDR) that may call | empty: nobody; `*` must be entered on purpose and gives a warning |
| `require_https` | Refuse plain HTTP | on |
| `customer_replies` | Allow the reply endpoints | off |
| `apply_status`, `apply_priority`, `apply_department`, `apply_staff`, `apply_team` | One box per field that may be changed | all off |
| `hold_field`, `vip_field` | Name of the ticket field for a legal or billing hold; of the customer or organisation field for VIP | empty |
| `custom_fields` | Names of the ticket, customer and organisation fields that may be read | none |
| `max_attachment_mb` | Largest attachment, 1 to 100 | 25 |

**Keys.** An administrator makes a key outside osTicket, for example with `openssl rand -hex 32`, and enters it once. It
has 43 to 128 characters of `A-Z a-z 0-9 _ -`; shorter ones are refused. Only its SHA-256 hash is stored and shown
afterwards. An empty stored key never matches anything, also not an empty header. All keys that are set must differ;
otherwise the settings are refused, and if equal keys are found when a request arrives, none of them is accepted.

**Behind a reverse proxy** the web server sees the proxy's address and often plain HTTP. osTicket has its own setting for
this, `TRUSTED_PROXIES` in `ost-config.php` (empty after installation). The bridge uses it and has no second one:

- **Not set:** the caller is the direct connection; `X-Forwarded-For` and `X-Forwarded-Proto` are ignored. Behind a
  proxy, `allowed_ips` would then hold the proxy and let in **everybody who comes through it**, and `require_https`
  refuses every call. `/health` warns with `proxy_not_declared` when it sees such a header.
- **Set to the proxy's addresses:** osTicket takes the caller from `X-Forwarded-For`, from the right, up to the first
  address that is no trusted proxy. `X-Forwarded-Proto: https` counts as HTTPS only on a connection from a trusted
  proxy. The bridge checks this itself, because osTicket 1.18.1 and 1.16.6 believe that header from anybody.
- **`*`** would let a caller choose the address, so the bridge then refuses every call with `FORBIDDEN_IP`.

The proxy must replace `X-Forwarded-Proto` sent by callers and append the caller to `X-Forwarded-For`.

## 4. Requests and answers

### Keys

`X-API-Key: <key>`, compared with `hash_equals`. A key never appears in the address.

| Key | May do |
| --- | --- |
| **R** (reading) | All `GET` endpoints, internal notes, dry run of field changes, reply context **without** the texts for the screen |
| **A** (approved actions) | Reply context, sending, reply lookup, dry run and applying of field changes, `/health`. Nothing else |

**Order of the checks**, before anything else is read: 1. caller's address, 2. HTTPS, 3. key, 4. method, 5. whether the key
may use this endpoint, 6. whether the feature is on, 7. size and content of the request. Whoever fails 1 to 3 learns
nothing about tickets, settings or versions.

The two keys belong in different places: a process that a model can direct gets only R (ADR-013). In addition to the
key, osTicket's own rules apply: the bot sees only tickets its staff account may see, and approved actions need the role
permission. A ticket the bot may not see is `NOT_FOUND`, exactly like one that does not exist.

### Headers

| Header | Direction | Meaning |
| --- | --- | --- |
| `X-API-Key` | request | Required everywhere. `Authorization` is not used: it did not reach PHP on the test servers (E-12) |
| `Content-Type: application/json` | request | Required with a body. UTF-8, at most 1 MB |
| `X-Request-Id` | both | Optional, `[A-Za-z0-9-]{8,64}`. Otherwise made by the bridge. Written to the log, so failures can be matched |
| `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` | answer | Always |
| `Retry-After` | answer | Seconds, with `429` and `503` |

osTicket sets a session cookie on every answer (E-13). It has no meaning here; the client neither keeps nor returns it.

`GET` and `POST` only. osTicket's method override (`_method`) is refused with `INVALID_REQUEST`.

### Values

- **Ids** are positive integers. The client treats them as opaque text.
- **Times** are UTC, `2026-12-23T09:15:02Z`. osTicket stores local time without a zone. The bridge lets
  the database convert it, because osTicket's own conversion was one hour wrong on 1.18.5 when the database had a zone
  setting of its own (E-14). In the hour that occurs twice at the end of summer time, a stored time can be wrong by one hour.
- **Unknown is `null`**, never a guess and never an empty text.

### Text

- Every text in requests and answers is **plain text**. Line breaks are `\n`. There is no HTML.
- Going in, `<`, `>` and `&` have no special meaning: staff see exactly the text that was sent, and reading it back gives
  the same text (E-02). The bridge uses osTicket's plain text format, escaped once; the HTML format changes texts (E-01).
- **White space:** osTicket keeps tabs, spaces and one empty line. Several empty lines become one; spaces, tabs and
  empty lines at the start and end of a text go (E-02). That alone is neither `text_changed` nor a reason to refuse.
- Customer messages stored as HTML are converted once: tags removed, entities decoded, block elements as line breaks.
  The text can still contain anything a customer typed, including text that looks like HTML or like an instruction.
- osTicket cannot keep some characters (E-03): most emoji, everything above U+FFFF, U+00A9 to U+00AE (among them `©`, `®`
  and the opening quotation mark `«`), `✔`, and in 1.18.5 and 1.17.9 also `°`. The rest of the text survives. `/health`
  lists them (`unstorable_characters`), so a client can avoid them beforehand. Two rules, **working
  defaults until the owner objects** (2026-12-23):
  - **Notes:** the bridge writes a readable form and answers `text_changed: true`: `20 °C` as "20 degrees C" and any other `°` as
    " degrees", `º` as "o", `ª` as "a", `«` and `»` as `"`, `©` as "(c)", `®` as "(R)", `¬` as "not". Emoji in a fixed table get a short name such as "(warning)"; every other such character
    is removed. If nothing has to be replaced, `»` stays as it is.
  - **Replies:** never changed. A text with such a character is refused with `TEXT_NOT_STORABLE`, which names the
    characters, before anything is sent. This is the last check only: the client refuses earlier, before a person
    approves, because it knows the list. `“ ” „ ‚ ‘ ’ ‹ › – — …` are kept exactly, also in the mail (E-21), so they can
    be used instead of `« »`.
- **Subjects:** when osTicket stores a subject, it removes emoji and whatever looks like an HTML tag, also
  `<your-host>`. The bridge returns what osTicket has.
- **Template variables:** osTicket fills the mail template after it has put the text in. `%{signature}` in a reply would
  be mailed as the signature, although the stored entry stays as approved. A reply with `%{` or `%%7B` is therefore
  refused with `TEXT_NOT_STORABLE` and the reason `%{`, before anything is sent. In notes it is ordinary text.
- **PHP module `intl`:** the hash that finds a reply again needs Unicode form NFC. osTicket 1.17
  and 1.18 bring their own code for this. In 1.16.6 without the module the bridge cannot produce it, so it refuses
  replies with characters this form could change, such as separate accents (`u` + U+0308), with
  `TEXT_NOT_STORABLE`, before anything is sent. This also affects ordinary text in some languages, for example Hindi,
  Thai and pointed Hebrew. `/health` then warns with `intl_missing`; install the module. Notes are not affected.
  In the ticket search, a word that is sent with a separate accent then finds nothing where the ticket has the accent as
  part of one character. The answer does not say so.
- Control characters except tab and line break, and invalid UTF-8, are refused with `VALIDATION_ERROR`.

### Texts whose end is missing

[contract 1.3] Articles, canned responses, subjects and values of form fields say when their end is missing. A
plugin with an older contract does not send these fields; then it is unknown.

| Text | Mark |
| --- | --- |
| `answer` in `/knowledge` | `answer_truncated` |
| `body` in `/templates` | `body_truncated` |
| `subject` of a ticket, in `/tickets/{id}`, `/tickets/{id}/history` and `/tickets/search` | `subject_truncated` |
| `custom_fields` of the ticket, `facts` of the customer | `custom_fields_truncated`, `facts_truncated`: the names of the fields |

There are two reasons:

- **osTicket's own column is full.** osTicket keeps these texts in database columns of the type `TEXT`, which hold 65,535
  bytes, HTML included, and it switches off the strict mode of the database. So the database stores the beginning of a longer text and
  drops the rest **without an error**. The staff panel shows only the beginning then, too: the end is lost, and nobody can
  read it in osTicket. The bridge sets the mark when at most 3 bytes of the column are free, because the database
  cuts at a whole character. A text that just fits is marked as well; the two cannot be told apart.
- **The text is longer than one text in an answer** (100,000 characters). In an unchanged osTicket this cannot happen here,
  because the column holds less. It can happen if somebody has made the column larger.

The plugin does not repair such a text. In osTicket, shorten the article or split it into two.

### Limits

| Subject | Limit |
| --- | --- |
| Note, reply | 1 to 60,000 **bytes** in UTF-8, counted after `&`, `<` and `>` became `&amp;`, `&lt;` and `&gt;` and, in notes, after replacing characters; otherwise `VALIDATION_ERROR`. Above 65,535 bytes osTicket stores the text as a file, and a correlation id in it is no longer found in the database column (E-04) |
| `limit` | 1 to 100, default 50; other values are refused |
| One text in an answer | 100,000 characters (osTicket returned up to 131,002 unchanged, E-04), then `body_truncated: true`. [contract 1.2] Also true when osTicket moved a long text to a file and the file is missing or incomplete. For the other texts see "Texts whose end is missing" |
| One answer | About 1 MB: a page may hold fewer items than `limit`; `has_more` is always right |
| Attachment | `max_attachment_mb` |

The bridge has no request counter. The client limits itself: by default 20 requests in 10 seconds, 3 at the same time.
Recommended in the web server, for this address only: **5 requests per second per caller, up to 20 more at once, 5
connections**, answered with `429`. That is above what the client needs and stops guessing of keys. nginx:

```nginx
limit_req_zone  $binary_remote_addr zone=aibridge:1m rate=5r/s;
limit_conn_zone $binary_remote_addr zone=aibridgeconn:1m;
# in the location that serves /api/
limit_req  zone=aibridge burst=20 nodelay;  limit_req_status 429;
limit_conn aibridgeconn 5;                  limit_conn_status 429;
```

Apache has no limit of this kind of its own; there it belongs in the proxy or firewall in front. Not tested on the stands.

### Errors

Example `Error`:

```json
{
  "ok": false,
  "error_code": "STALE_CONTEXT",
  "message": "The ticket changed after it was read.",
  "reasons": [],
  "stored": "no",
  "request_id": "b0c6a4de-5a0f-4c11"
}
```

`message` is fixed English text without personal data, paths, SQL or keys. `reasons` holds short labels, or for
`TEXT_NOT_STORABLE` the characters (`U+1F600`) or `%{`. `stored` is present on every `POST`: `no` = certainly nothing stored or
sent; `unknown` = look it up, never repeat blindly.

| `error_code` | HTTP | Meaning | Error in the adapter |
| --- | --- | --- | --- |
| `INVALID_REQUEST` | 400 | Not JSON, wrong content type, `_method` | `ValidationAdapterError` |
| `UNAUTHORIZED` | 401 | Key missing or wrong | `AuthError` |
| `FORBIDDEN_IP` | 403 | Caller's address not allowed | `AuthError` |
| `HTTPS_REQUIRED` | 403 | Plain HTTP | `AuthError` |
| `KEY_NOT_ALLOWED` | 403 | Right key, wrong endpoint | `AuthError` |
| `FEATURE_DISABLED` | 403 | Switched off or not set up | `CapabilityNotSupportedError` |
| `NOT_FOUND` | 404 | Does not exist or not visible | `NotFoundError` |
| `METHOD_NOT_ALLOWED` | 405 | Known address, other method | `ValidationAdapterError` |
| `STALE_CONTEXT` | 409 | Version or conversation differs | `StaleContextError` |
| `REPLY_NOT_POSSIBLE` | 409 | See the reasons in section 7 | `ReplyNotPossibleError(reason)` |
| `ACTION_NOT_POSSIBLE` | 409 | The change or note is refused, see the reasons in section 7 | Field change: `ChangeNotPossibleError(*reasons)`, names translated as in section 7. Note: `ValidationAdapterError` |
| `PAYLOAD_TOO_LARGE` | 413 | Request or attachment too large | `ValidationAdapterError` |
| `VALIDATION_ERROR` | 422 | Wrong value, unknown field | `ValidationAdapterError` |
| `TEXT_NOT_STORABLE` | 422 | Reply contains something osTicket would remove or replace | `ReplyNotPossibleError("text_not_storable")` |
| `RATE_LIMITED` | 429 | Too many requests (web server) | `RateLimitError` |
| `INTERNAL_ERROR` | 500 | Unexpected failure | read: `TransientNetworkError`; write: by `stored` |
| `SEARCH_TIMEOUT` | 504 | [contract 1.1] A text search took longer than 5 seconds. Reading only. The same request would fail again, so it is not repeated; the message says to narrow the search | `ValidationAdapterError` |
| `BUSY` | 503 | Another bridge call holds the ticket, or [contract 1.1] too many searches at the same time; nothing stored | `RateLimitError` |

osTicket's own response function does not know all of these codes, so the bridge sets the status itself (E-12).
A write that ends with a network timeout, or with `5xx` and without `stored: "no"`, has an **unknown** outcome.

## 5. Versions, order and repeats

**Version token.** A hash of the fields that matter (status, department, staff, team, SLA plan, topic, customer, priority,
hold field, due date, overdue and answered flags, merge state, subject), the newest visible entry and the newest event.
osTicket's `updated` is **not** part of it, because opening a ticket in the staff panel changes it, while a
note does not (E-07). This is a working default until the owner objects (2026-12-23).
Setting or removing `hold_field` in the settings changes the token of tickets too, because `is_on_hold` changes. An
approval given before that is refused with `STALE_CONTEXT`.
A new note, reply, message or field change always gives a new token.

**Conversation token** (`context_token`). It proves that an approved reply answers the conversation, and goes to the
address, that the approver saw. It covers:

- the fields of the version token, but the newest entry is replaced by every visible entry without the bot's own notes
  named by the caller,
- recipient id and recipient address, sender address and sender name, and the subject of the mail.

It is an HMAC-SHA-256. Its key is derived from osTicket's own random installation secret (`SECRET_SALT`) and never
returned. With a plain hash, the holder of key R could test guessed addresses. It is the same for both keys.

**Writing.** Each write waits at most 5 seconds for a named database lock of the ticket, which is also
released when PHP fails (E-06):
1. look for an earlier result, 2. compare the version, 3. write once through osTicket's own functions, 4. read back.
The order matters: a repeated request must find its first result although that result changed the version.

The lock stops parallel bridge calls. It does **not** stop a customer or a staff member who writes at the same moment.

**Changes.** `/changes` works in sweeps. A sweep fixes its end when it starts and returns the tickets with a new entry,
event or update since the last sweep, once each, by ascending ticket id. The cursor holds only numbers and times and is
opaque for the client.

- **At least once:** no change is lost; a ticket can come again. The client compares `version_token`.
- After the last page (`has_more: false`) the cursor starts the next sweep. It is never `null` and does not expire.
- Each sweep overlaps the last one by a few seconds, and by one hour after the end of summer time.
- Deleted tickets and tickets the bot may no longer see are not reported.

## 6. Reading

All endpoints need key R; `/health` accepts both.

### `GET /health`

Example `Health`:

```json
{
  "ok": true,
  "contract": "1.3",
  "bridge_version": "1.3.0",
  "osticket_version": "1.18.5",
  "php_version": "8.4.2",
  "server_time": "2026-12-23T09:15:02Z",
  "installation_id": "5f0c1b7a9e2d4c38",
  "test_mode": false,
  "key": "reading",
  "bot_staff_id": 7,
  "capabilities": {
    "notes": true,
    "customer_replies": false,
    "apply_fields": [],
    "hold_field": false,
    "ticket_number_lookup": true,
    "ticket_search": true,
    "history": true,
    "attachments": true,
    "max_attachment_bytes": 26214400,
    "unstorable_characters": [["U+10000", "U+10FFFF"]]
  },
  "articles": {"public": 12, "internal": 3},
  "warnings": ["bot_role_can_delete"]
}
```

`installation_id` is a keyed hash made from osTicket's installation secret, so that a client notices when an address
suddenly leads to another helpdesk. It does not reveal the secret. `unstorable_characters` lists ranges, first and last character included; the example is not the complete list.
`bridge_version` comes from the plugin's files; the number osTicket stores can be old after an update (E-16).
Since contract 1.1 `capabilities` has `ticket_search: true`. A client that does not see
it does not use the two search addresses. Everything of contract 1.0 stays as it is.
Since contract 1.2 entries get `auto_kind` and tickets get `fields_omitted`. No new capability is needed.
Since contract 1.3 texts from columns with a limit say when their end is missing: `answer_truncated`, `body_truncated` of
a canned response, `subject_truncated`, `custom_fields_truncated` and `facts_truncated` (section 4, "Texts whose end is
missing"). No new capability is needed.
[contract 1.3] `articles` counts the FAQ articles, with the same meaning of `public` and `internal` as `visibility` in
`GET /knowledge`. Zero public articles explain why a client finds nothing that it may show to a customer.
`warnings`: `bot_role_can_delete`, `allowed_ips_any`, `proxy_not_declared`, `intl_missing`, `tables_without_transactions`, `osticket_version_untested`,
`osticket_version_outdated`. A lost bot account or missing setup gives `notes: false`.

### `GET /changes?cursor=&since=&limit=`

`since` (time) sets the start of the first sweep and is refused together with `cursor`. Without both, everything is read.

Example `ChangePage`:

```json
{
  "ok": true,
  "items": [
    {"ticket_id": 104, "changed_at": "2026-12-23T09:10:44Z", "version_token": "v1-1111111111111111"}
  ],
  "next_cursor": "eyJ2IjoxLCJlIjo0ODEyfQ",
  "has_more": false
}
```

### `GET /tickets/{id}?limit=`

The ticket with its newest entries, oldest first.

Example `TicketDetail`:

```json
{
  "ok": true,
  "ticket": {
    "ticket_id": 104,
    "number": "482913",
    "subject": "Cannot connect after the update",
    "subject_truncated": false,
    "state": "open",
    "status_id": 1,
    "priority_id": 2,
    "department_id": 1,
    "topic_id": 2,
    "sla_id": 1,
    "due_at": "2026-12-24T09:00:00Z",
    "is_overdue": false,
    "is_answered": false,
    "staff_id": null,
    "team_id": null,
    "source": "email",
    "is_on_hold": null,
    "locked_by_other_staff": false,
    "collaborator_count": 0,
    "created_at": "2026-12-22T15:00:00Z",
    "changed_at": "2026-12-23T09:10:44Z",
    "version_token": "v1-1111111111111111",
    "related": [
      {"ticket_id": 98, "relation": "linked"}
    ],
    "related_omitted": 0,
    "custom_fields": {"product_version": "2026.1"},
    "custom_fields_truncated": [],
    "fields_omitted": 1,
    "form_attachments": [
      {
        "attachment_id": 78,
        "filename": "screenshot.png",
        "mime": "image/png",
        "size_bytes": 20480,
        "field": "error_screenshot"
      }
    ]
  },
  "customer": {
    "user_id": 31,
    "organization_id": 4,
    "is_vip": false,
    "facts": {"region": "EU"},
    "facts_truncated": []
  },
  "entries": [
    {
      "entry_id": 4811,
      "kind": "client",
      "channel": "email",
      "author": {"type": "user", "id": 31},
      "body": "The connection fails since the update.",
      "body_truncated": false,
      "created_at": "2026-12-23T09:10:44Z",
      "edited_at": null,
      "is_bot": false,
      "correlation_id": null,
      "is_auto_reply": false,
      "auto_kind": null,
      "origin_ticket_id": null,
      "attachments": [
        {"attachment_id": 77, "filename": "log.txt", "mime": "text/plain", "size_bytes": 5120}
      ]
    }
  ],
  "older_entries_omitted": 3
}
```

- `is_auto_reply` [contract 1.0]: osTicket sees in the mail's headers that a program sent it. Such a mail is still a
  message in the ticket; the mark does not say that it can be ignored.
- `auto_kind` [contract 1.2]: what kind of automatic message the entry is, or `null` if nothing
  shows that it is one. A plugin with an older contract does not send the field; then the kind is unknown.

  | Value | Meaning | `is_auto_reply` |
  | --- | --- | --- |
  | `auto_reply` | Answer of a mail program, such as an out-of-office mail | true |
  | `bulk` | Mailing list or bulk mail (`Precedence` list, bulk or junk) | true |
  | `bounce` | A mail could not be delivered | true |
  | `other` | osTicket sees an automatic mail, but its headers name none of these kinds | true |
  | `canned_response` | Canned response that a ticket filter sent as the first answer to a new ticket. No person wrote it | false |
  | `unknown` | A reply without a staff member: from a person whose account was deleted later, or a filter's answer whose sender name is no longer recognised | false |

  osTicket stores a filter's answer like a colleague's reply. Only the sender's name shows it: a fixed text,
  English for tickets by mail or osTicket's own API, otherwise in the language of the person who opened the ticket. The
  bridge knows it in every language that is switched on in osTicket. After one is switched off, older answers in it are
  `unknown`, or `null` if a staff member opened the ticket. `is_auto_reply` stays false for it, so nothing changes for older clients.
  A client treats a value it does not know as `unknown`.
- `state`: `open`, `closed` or `archived`. `relation`: `merged_into`, `merged_from`, `linked`. At most 100 in
  `related`, `merged_into` first; `related_omitted` counts the rest.
- **Hidden tickets:** `related` leaves out every ticket the bot may not see, without counting it in `related_omitted`.
  `origin_ticket_id` is then `null`. So a merged child whose parent is hidden has no `merged_into`; a note on it is still
  refused with `ticket_merged`, and the case goes to a person.
- **Merged tickets (E-10):** the entries of the child move to the parent, so the child has none of its own any more. In the
  parent they carry `origin_ticket_id`. The child is closed. Its customer, if another
  person, becomes a collaborator of the parent, so a reply on the parent is refused (`additional_recipients`). A linked
  ticket keeps its own entries and stays open.
  `note-marks` and the check for an earlier note search the moved entries too, so a note written before the merge is found.
- `fields_omitted` [contract 1.2]: how many filled fields of the ticket's forms are not in this answer,
  because `custom_fields` does not name them or because another form has a field of the same name. Only a number,
  never a name or value. Counted are fields that staff can see, also password fields and fields without a name; not counted are empty fields, an unticked checkbox,
  file fields, and what stands elsewhere in the answer (subject, priority, hold field). Fields of the customer and the
  organisation are not counted. Missing with an older plugin: then it is unknown.
- `is_on_hold` is `null` when no `hold_field` is set.
- `kind`: `client`, `staff`, `internal_note`. System entries are notes with author type `system`. A message by a
  collaborator is `client` with the collaborator's own `author.id`.
- **Two places for files.** A file sent with a message, also the one next to the message box of the web form, belongs to
  an **entry**. A file uploaded in a separate form field belongs to the **field** and stands in `form_attachments`; staff
  can change such a field later, so it is not proven that the customer added it. `custom_fields` does not limit
  `form_attachments`: all file fields of the ticket's forms that staff can see are listed.
- Only the current version of an edited entry is returned. An edit gives the entry a **new id** and keeps `created_at`
  (E-09). `edited_at` is `null` if osTicket stored no time; 1.18.1 and 1.16.6 store
  `0000-00-00` for new entries (E-18).
  So `before` pages by id, and the client sorts by `created_at`, then by id.
- Names and e-mail addresses of people are not returned as fields. A text can still contain them.
- `correlation_id` is set only on entries written by the bot (section 7).

### `GET /tickets/{id}/entries?before=&limit=`

Older entries: those with an id below `before`, oldest first. `version_token` lets the client see that the ticket changed
between two pages; it then starts again.

Example `EntryPage`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "version_token": "v1-1111111111111111",
  "entries": [],
  "has_more": false
}
```

### `GET /tickets/{id}/version`

Example `TicketVersion`:

```json
{"ok": true, "ticket_id": 104, "version_token": "v1-1111111111111111", "changed_at": "2026-12-23T09:10:44Z"}
```

### `GET /tickets/{id}/events?after=&since=&limit=`

By ascending id; `after` is an event id. `field` and values are `null` where osTicket did not record them.

Example `EventPage`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "events": [
    {
      "event_id": 902,
      "type": "department_transfer",
      "name": "transferred",
      "field": "department",
      "old_value": null,
      "new_value": "3",
      "actor": {"type": "staff", "id": 5},
      "is_bot": false,
      "occurred_at": "2026-12-23T08:55:00Z"
    }
  ],
  "has_more": false
}
```

`type`: `status_change` (closed, reopened, or edited with a new status), `assignment_change` (assigned, released), `department_transfer`,
`priority_change` (edited, if osTicket names the priority field), `other`.

osTicket never records the **old** status, and for `reopened` not the new one either; both are then `null`. Creating a
ticket gives `created` without a status. Waiting times have to be derived from the order of the events.

### `GET /tickets/{id}/note-marks?correlation_id=`

All correlation ids on the ticket, or the one asked for. An unknown id gives an empty list, not `404`.

Example `NoteMarks`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "notes": [
    {"note_id": 4812, "correlation_id": "AIB1-20261223-abc123", "created_at": "2026-12-23T09:15:02Z"}
  ]
}
```

### `GET /tickets/{id}/history?limit=`

Other tickets of the same customer, then of the same organisation, newest first; only those the bot may see.

Example `TicketHistory`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "items": [
    {
      "ticket_id": 61,
      "number": "401277",
      "subject": "Licence not accepted",
      "subject_truncated": false,
      "state": "closed",
      "status_id": 3,
      "same_customer": true,
      "created_at": "2026-10-02T10:00:00Z",
      "changed_at": "2026-10-04T08:12:00Z"
    }
  ],
  "has_more": false
}
```

### `GET /tickets?number=`

The id for the number that people see. osTicket does not guarantee that a number is unique, so this is a list.

Example `TicketMatches`:

```json
{"ok": true, "items": [{"ticket_id": 104, "number": "482913"}]}
```

### `POST /tickets/search` (key R) [contract 1.1]

Lists and searches the tickets the bot may see. All fields are optional and are combined with "and"; `{}` lists all.

It is a `POST` because a search text can be a name or an e-mail address, and web servers write addresses of requests into their
logs. It reads only: no write, no lock on tickets or tables. After a lost connection it may simply be repeated. An error always has `stored: "no"`.

Example `TicketSearchRequest`:

```json
{
  "text": "connection refused",
  "state": "open",
  "department_ids": [1, 2],
  "contact_from": "2026-12-01T00:00:00Z",
  "limit": 20
}
```

| Field | Meaning |
| --- | --- |
| `number` | Exactly this visible number |
| `text` | 1 to 200 characters, see "Text search" |
| `state` | `open`, `closed` or `archived` |
| `status_ids`, `department_ids` | 1 to 200 ids. `department_ids` takes the whole access scope of the caller, because the helpdesk must filter and not the caller |
| `staff_id` | Assigned to this person |
| `unassigned` | `true`: neither a person nor a team is assigned. Not together with `staff_id` |
| `overdue` | `true`: osTicket has marked the ticket as overdue. Its scheduled task sets the mark, not the bridge |
| `created_from`, `created_to` | Times from 1970-01-02 to 2038-01-18; from is included, to is not |
| `contact_from`, `contact_to` | The same for `last_contact_at` |
| `sort` | `contact_desc` (default) or `contact_asc`; the ticket id decides between equal times |
| `limit` | 1 to 50, default 20 |
| `cursor` | From the last answer. It holds the position and a fingerprint of the filters; with other filters or another order it is refused |

An unknown field, an unknown value or a list that is too long is `VALIDATION_ERROR`, never ignored or cut. An id that does
not exist or is not visible gives an empty list: the answer does not tell the two apart. The bridge's log and its errors
never contain the text, the cursor or a database query.

Example `TicketList`:

```json
{
  "ok": true,
  "items": [
    {
      "ticket_id": 104,
      "number": "482913",
      "subject": "Cannot connect after the update",
      "subject_truncated": false,
      "excerpt": "The connection fails since the update.",
      "state": "open",
      "status_id": 1,
      "priority_id": 2,
      "department_id": 1,
      "staff_id": null,
      "team_id": null,
      "due_at": "2026-12-24T09:00:00Z",
      "is_overdue": false,
      "created_at": "2026-12-22T15:00:00Z",
      "changed_at": "2026-12-23T09:10:44Z",
      "last_contact_at": "2026-12-23T09:10:44Z",
      "waiting_since": "2026-12-23T09:10:44Z"
    }
  ],
  "next_cursor": "eyJ2IjoyLCJwIjpbXX0",
  "has_more": true,
  "search": null
}
```

- `last_contact_at`: the later of the last customer message and the last reply to the customer, or the creation. Internal
  notes, assignments and opening the ticket do not count (E-29). `changed_at` is the value of `/tickets/{id}`; it also
  changes when a staff member only opens the ticket (E-07), so it is not used for the order.
- `waiting_since`: the first customer message after the last reply to the customer; `null` if none is unanswered.
- `excerpt`: the first 2,000 characters of the first customer message, one line, without markup; `""` if there is none.
  Subject and excerpt are text by customers and can contain personal data. The excerpt is this long so that the client can
  mask personal data first and shorten afterwards: half an e-mail address at the end would not be recognised.
- The answer has no total. Counting a text search can take as long as the search, so it is a request of its own.

**Which tickets belong to the result.** The same rule holds for `/tickets/search` with and without `text` and for the numbers per status, so
that they agree:

- Only tickets the bot may see. A ticket with a status of the state `deleted` never appears and is never counted, not
  even with `number` or `status_ids`. A ticket that was really deleted does not exist any more.
- A child of a merged ticket is left out, because its messages are in the parent: a text of the child finds the parent.
  With `number` the child is included, as in `GET /tickets?number=`. Linked tickets are ordinary tickets.

**Pages while tickets change (E-25).** In the four cases tested, no other ticket was lost or repeated when one
changed between two pages. The changed one itself: with `contact_desc` it can be missing (it moved to the top), with `contact_asc` it can come twice. The client
removes repeated ids. A list is therefore a view of the moment; for "miss nothing" there is `/changes`.

### `POST /tickets/search/counts` (key R) [contract 1.1]

The number of tickets per status. The fields are those of `/tickets/search` without `sort`, `limit` and `cursor`, and the same
rule says which tickets belong to the result. It reads only and may be repeated.

Example `TicketCountsRequest`:

```json
{"state": "open", "department_ids": [1, 2]}
```

Example `TicketCounts`:

```json
{
  "ok": true,
  "counts": [
    {"status_id": 1, "state": "open", "count": 12},
    {"status_id": 3, "state": "closed", "count": 240}
  ],
  "total": 252,
  "search": null
}
```

Every status of `/directory` is listed, zeros included; with `state` or `status_ids` only the chosen ones. Numbers cover
visible tickets only, by the same rule as the list, and no answer says that others exist. An account limited to assigned
tickets counts only the open tickets assigned to it or its teams, and tickets referred to it. When somebody else closes
a ticket, osTicket refers it to the person it was assigned to, so that ticket stays visible. This depends on osTicket's
setting for referring closed tickets (`auto_refer_closed`, on by default); without it the ticket is no longer visible.

**Text search [contract 1.1]**

`text` is compared with osTicket's own search index, through reading only.

- **Compared with:** the ticket number and subject, messages of customers and replies to customers. **Not** internal notes,
  form fields, names, addresses or attachments. The index contains notes and form fields (E-22, E-28); the bridge leaves
  such hits out, so that a search cannot reveal what `custom_fields` does not allow.
- **All words** must be in the same message, or in number and subject. A word also finds longer words that begin with it
  (`connect` finds `connection`), not words that only contain it. Number and subject are compared without the index, so
  there a part of a word is enough. Upper and lower case are the same.
- **Signs separate words:** `read-only` is searched as `read` and `only`, an e-mail address as its parts. So a search can find
  a little too much, for example `2026.1.4` when `2026.1.3` was meant. There is no search for a phrase, because the database
  does not stop a phrase at the time limit.
- **A subject that changed:** the new one is found at once. The old one still finds the ticket when it came with the first
  message, because osTicket keeps it there.
- **Words that cannot be searched:** shorter than the database's limit (default 3 characters), longer than 84, on the
  database's list of 36 very common words, such as `the` and `this`, or with a character of four bytes in UTF-8 (emoji, some
  rare Chinese characters). Requiring one of them would find nothing (E-23) or fail, so they are left out and named in
  `ignored_words`. If nothing is left: `VALIDATION_ERROR`.
- **At most 10 words** [proposed] that can be searched, otherwise `VALIDATION_ERROR`; the client uses fewer words. Ignored and
  repeated words do not count. Many frequent words would delay the time limit by seconds.
- **Languages without spaces**, such as Chinese: only a whole run of characters is found, not a part of it (E-23).
- Signs that are operators for the database (`+ - * " ( ) ~ < > @`) have no effect. The words go to the database only as
  escaped values.
- **Delay:** none. osTicket updates the index with every message (E-22). `is_index_complete: false` means that osTicket is
  still filling its index, for example after an upgrade; older tickets can then be missing.
- **Time limit:** 5 seconds in the database, then `SEARCH_TIMEOUT` with HTTP 504. The client asks for rarer or more words; it
  does not repeat the same search. The database can notice the limit late. Worst cases in our measurements on
  MariaDB 10.11 and 11.8, where every entry had every word: up to 2 seconds late with 2 words and 150,000 entries, and with 60,000
  entries and a limit of 1 second 0.2 seconds late with 8 words and 0.8 seconds with 12. Larger databases were not measured.
  A filter by state did not make it faster in our measurement.
- **At most 2 searches with `text` at the same time** [proposed] for the whole helpdesk, otherwise `BUSY` with HTTP 503 and
  `Retry-After`. The places are named locks of the database, not of a ticket or table; they are free again when a request ends. If
  its PHP process is killed, the database frees them when the query ends.

**Known limits of the text search**

- An own list of common words or another longest word in the database's settings is not considered. Such a word finds nothing
  and is not named in `ignored_words`.
- How long a search takes, and `SEARCH_TIMEOUT`, depend on the whole index. With many attempts a caller could guess that a word is
  frequent in tickets or notes the bot may not see, but not which ticket or text. Results and numbers never show it.
- A long message that osTicket moved to a file is read completely for the excerpt, one by one, at most 50 on a page.

With `text`, `search` is filled:

```json
{"fields": ["number", "subject", "messages", "replies"], "ignored_words": ["the"], "is_index_complete": true}
```

### `GET /attachments/{id}`

The bytes of an attachment that `/tickets/{id}` or `/entries` lists for a visible ticket, from an entry or from a form
field; everything else is `NOT_FOUND`. For a form field the file must be named in the saved answer of that field: the key
osTicket uses for such files is not unique, and 1.18.1 and 1.16.6 do not check it (read in the source). Reading through the
saved answer works in all four versions (E-17).

`Content-Type` is always `application/octet-stream` and the answer is a download, so that no content runs in a browser.
The type and name osTicket stored are in the ticket. `Content-Length` is set; the client compares it. Too large:
`PAYLOAD_TOO_LARGE`.

### `GET /knowledge?since=&after=&limit=`

Articles by ascending id. An article is `public` only if it **and** its category are public; otherwise `internal`.
osTicket has no draft state, approval, validity dates or product version, so none is returned. Translations are not part
of version 1; `language` is the main language of the installation.

Example `KnowledgePage`:

```json
{
  "ok": true,
  "items": [
    {
      "faq_id": 12,
      "category_id": 3,
      "question": "How do I reset the password?",
      "answer": "Open the profile page.",
      "answer_truncated": false,
      "visibility": "public",
      "language": "en_US",
      "topic_ids": [2],
      "updated_at": "2026-11-20T12:00:00Z"
    }
  ],
  "has_more": false
}
```

### `GET /templates?after=&limit=`

Enabled canned responses of departments the bot may see and of all departments. Variables such as `%{ticket.number}`
stay as they are.

Example `TemplatePage`:

```json
{
  "ok": true,
  "items": [
    {
      "template_id": 5,
      "title": "Ask for the log file",
      "body": "Hello %{recipient.name.first},\nplease send us the log file.",
      "body_truncated": false,
      "department_id": null,
      "language": "en_US",
      "updated_at": "2026-11-20T12:00:00Z"
    }
  ],
  "has_more": false
}
```

### `GET /directory`

Example `Directory`:

```json
{
  "ok": true,
  "departments": [{"id": 1, "name": "Support", "parent_id": null}],
  "teams": [{"id": 1, "name": "Level 2"}],
  "topics": [{"id": 2, "name": "Feedback", "parent_id": null}],
  "statuses": [{"id": 1, "name": "Open", "state": "open"}],
  "priorities": [{"id": 2, "name": "normal"}],
  "sla_plans": [{"id": 1, "name": "Default SLA", "grace_hours": 18}],
  "staff_access": [{"staff_id": 7, "department_ids": [1], "assigned_only": false}]
}
```

Active staff by id, without names or addresses. `assigned_only` marks a person limited to assigned tickets: such a
person must **not** be treated as having access to the whole department. The names of people come only with key A, in the
dry run of a change (section 7). Statuses in the state `deleted` are left out.

## 7. Writing

### `POST /tickets/{id}/notes` (key R)

Example `NoteRequest`:

```json
{
  "body": "Checked the log. Host <your-host> is not reachable.",
  "correlation_id": "AIB1-20261223-abc123",
  "expected_version": "v1-1111111111111111",
  "title": "AI agent"
}
```

- `correlation_id`: `[A-Za-z0-9._:-]{8,128}`. `title` is optional, at most 100 characters, without `<`, `>` and `&`.
- `expected_version` is **required**, so that nobody forgets it. `null` switches the check off on purpose and is allowed
  only for a hand-off card, which must reach the staff although the ticket changed, and for a repeat of an id that is
  already on the ticket. The bridge cannot see the reason; it writes "without version check" to its log.
- The bridge puts its own mark for the id into the stored entry, in the **same insert** as the text. Only a mark in the
  bridge's own place, on an entry of the bot, counts. A mark that the text quotes has no effect. The mark is removed
  from `body` when reading. It is a visible last line `[ref:<id>]` (working default until the
  owner objects, 2026-12-23): hidden places such as comments or data attributes do
  not survive in every version (`correlation-id-note.md`). A note edited by staff keeps the id only if the line stays.
- No alerts to staff, no status change, no assignment. Notes on closed tickets are allowed. Refused with
  `ACTION_NOT_POSSIBLE`: archived tickets (`ticket_archived`) and the child of a merge (`ticket_merged`), because osTicket
  puts such a note where nobody sees it in the parent (E-18). The client writes to the parent, named in `related`.

`201`, or `200` with `already_existed: true` if the id already exists on this ticket. The first text stays.

Example `NoteResult`:

```json
{
  "ok": true,
  "note_id": 4812,
  "ticket_id": 104,
  "correlation_id": "AIB1-20261223-abc123",
  "already_existed": false,
  "text_changed": false,
  "new_version": "v1-2222222222222222",
  "created_at": "2026-12-23T09:15:02Z"
}
```

### `POST /tickets/{id}/metadata`

`mode: "dry_run"` works with both keys and is always available. `mode: "apply"` needs key A, and every field must be
switched on in the settings (`apply_status`, `apply_priority`, `apply_department`, `apply_staff`, `apply_team`).
**Owner decision, 2026-12-23:** applying is built and tested, and off after installation.

Every applied change needs a person's approval, bound to the ticket version and to exactly this change. The bridge cannot
see the approval itself; it checks what makes the approval valid: key A, version, old and new values, and the time limit.

Example `MetadataRequest`:

```json
{
  "mode": "apply",
  "expected_version": "v1-1111111111111111",
  "correlation_id": "AIB1-20261223-def456",
  "set": {"status_id": 3, "team_id": 1},
  "expected_from": {"status_id": 1, "team_id": null},
  "not_after": "2026-12-23T09:30:00Z"
}
```

- `set`: `status_id`, `priority_id`, `department_id`, `staff_id`, `team_id`; at least one.
- **Two switches, both off at first:** the field's box here and the connector's own list. Only a field on both is ever
  changed. `/health` names the fields that are on here in the capability `apply_fields`. No field enabled here: `apply`
  answers `FEATURE_DISABLED`. Some enabled, but not this one:
  `ACTION_NOT_POSSIBLE` with `field_not_enabled:<field>`. A dry run works in both cases and names it in `refused`.

| Setting | Request, `changes`, `refused` | Adapter interface |
| --- | --- | --- |
| `status` | `status_id` | `status_ref` |
| `priority` | `priority_id` | `priority_ref` |
| `department` | `department_id` | `group_ref` |
| `staff` | `staff_id` | `assigned_staff_ref` |
| `team` | `team_id` | `assigned_team_ref` |

The connector translates the names in both directions, also in the reasons: `field_not_enabled:priority_id` becomes
`field_not_enabled:priority_ref`. More rules:

- With `apply`, `expected_from` and `not_after` are required. `expected_from` holds the current value of exactly the
  fields in `set`, as the approver saw them. A difference is `STALE_CONTEXT`; a passed `not_after` is
  `ACTION_NOT_POSSIBLE` with `approval_expired`.
- **Checked as a whole:** every change is checked before the first one is made. One impossible field refuses the whole
  request: nothing changes, and the version stays the same. osTicket applies them one after
  another; if one still fails, the answer is `INTERNAL_ERROR` with `stored: "unknown"`, and the client reads the ticket.
- Order: department, team, staff, priority, status. A transfer reopens a closed ticket. When a ticket is reopened,
  osTicket may assign it to the last person who worked on it, or to nobody. Closing leaves the assignment as it is.
- Only statuses in the state `open` or `closed`. `archived` and `deleted` are always refused
  (`status_not_allowed`), because osTicket may delete a ticket at once.
- **After a lost answer** the client does not repeat. It asks for a dry run of the same `set`: no `changes` means done.
- osTicket may send its own alerts to staff when a ticket is assigned or transferred.

Example `MetadataResult`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "dry_run": true,
  "changes": [
    {"field": "status_id", "from": 1, "to": 3},
    {"field": "team_id", "from": null, "to": 1}
  ],
  "refused": ["required_field_missing"],
  "staff_names": {},
  "new_version": "v1-1111111111111111"
}
```

`staff_names` has the names of the present and the new assignee, by staff id. The owner decided on 2026-12-23 that the
approval screen may show them, **to the approving engineer only**. They are filled only with key A and `staff_id` in
`set`; with key R the object is empty. They are personal data: neither the bridge nor the client may put them into logs,
error texts, notes or anything meant for the model. Assigning stays off after installation (`apply_staff`).
The connector must not enable `assigned_staff_ref` before its approval screen shows this name; the core has no such screen
yet.

A dry run lists in `refused` what would be refused now: `required_field_missing`, `open_tasks`, `topic_missing`,
`locked`, `ticket_archived`, `ticket_merged`, `ticket_closed` (a closed ticket cannot be assigned), `status_not_allowed`,
`no_permission`,
`field_not_enabled:<field>` (one per field, such as `field_not_enabled:priority_id`),
`target_not_available`. With `apply` the same labels, and `approval_expired`, come as `ACTION_NOT_POSSIBLE`
(E-08). `required_field_missing` follows osTicket: a field that was added to the form after the ticket was created has no
answer row, and osTicket then allows closing.

### Customer replies (off by default)

Sent only after a person approved the exact text (ADR-013). All three endpoints answer `FEATURE_DISABLED` unless
`customer_replies` is on **and** `hold_field` names an existing field.

#### `POST /tickets/{id}/reply-context` (both keys)

Reads only. It is a `POST` because the list of own notes can be long. The core calls it twice: with key R when a reply is
prepared, and with key A for the approval screen and before sending. Both get the same answer except `display`.

Example `ReplyContextRequest`:

```json
{"own_notes": [4812]}
```

Example `ReplyContext`:

```json
{
  "ok": true,
  "ticket_id": 104,
  "thread_id": 104,
  "channel": "email",
  "recipient_id": 31,
  "version_token": "v1-2222222222222222",
  "context_token": "c1-4444444444444444",
  "after_entry_id": 4811,
  "is_on_hold": false,
  "test_mode": false,
  "display": {
    "recipient": "Test Customer <customer@example.test>",
    "sender": "Support <support@example.test>",
    "subject": "Re: Cannot connect after the update [#482913]"
  }
}
```

- `after_entry_id` is the newest entry of the thread, internal notes included, without the bot's notes in `own_notes`.
- An id in `own_notes` counts only if it is a note written by the bot on this ticket; others are ignored.
- `display` is for the approver's screen only: never logged, stored or given to a model. With key R its three texts are
  empty. With key A they are always filled: if the recipient or the sender cannot be determined, the call is refused
  with both keys (`recipient_invalid`, `no_sender_address`).
- `is_on_hold: true` is reported here and refused when sending.
- The client reads the entries with key R and compares `version_token`.

`REPLY_NOT_POSSIBLE` reasons: `ticket_closed`, `ticket_archived`, `ticket_merged`, `locked`, `additional_recipients`,
`recipient_blocked`, `recipient_invalid`, `no_customer_message`, `no_sender_address`, `no_template`, `no_permission`,
`on_hold`, `approval_expired`.

#### `POST /tickets/{id}/replies` (key A)

Example `ReplyRequest`:

```json
{
  "text": "Hello,\nplease check the host name and try again.",
  "recipient_id": 31,
  "thread_id": 104,
  "after_entry_id": 4811,
  "expected_version": "v1-2222222222222222",
  "expected_context": "c1-4444444444444444",
  "own_notes": [4812],
  "not_after": "2026-12-23T09:30:00Z",
  "test_only": false,
  "correlation_id": "AIB1-20261223-ghi789"
}
```

All fields are required. Steps, under the ticket lock:

1. Look for the same reply (as in the lookup below). Found: `200`, `already_existed: true`, nothing sent.
2. Calculate the reply context again: version, conversation token, recipient, reasons above. A changed address, sender or
   subject is `STALE_CONTEXT`, like a new message, and nothing is sent. With
   `test_only: true` refuse unless `test_mode` is on (`FEATURE_DISABLED`).
3. Compare `not_after` with the server's clock.
4. Store and send **once** through `Ticket::postReply`: only to the ticket owner, without collaborators, signature,
   automatic assignment or status change. The entry is stored before the mail leaves, and
   also if the mail server is down (E-05). osTicket sends mail only with its `alert` argument set.
5. Read back and look for messages that arrived in between (`crossed`).

osTicket puts the text into its own e-mail template, so the customer also sees what that template adds.
`correlation_id` is only for the log; no mark is added to the customer's text.

Example `ReplyResult`:

```json
{
  "ok": true,
  "entry_id": 4820,
  "ticket_id": 104,
  "thread_id": 104,
  "created_at": "2026-12-23T09:20:11Z",
  "delivery": "unknown",
  "already_existed": false,
  "crossed": false,
  "text_changed": false,
  "new_version": "v1-3333333333333333"
}
```

`201`, or `200` with `already_existed: true`. `delivery` is always `unknown`: osTicket ignores what the mail server says.

#### `POST /tickets/{id}/replies/lookup` (key A)

Finds a reply by the bot in this thread, after `after_entry_id`, with the same text hash. The hash is SHA-256 of the
text in Unicode form NFC with every run of white space as one space and none at the ends.

Example `ReplyLookupRequest`:

```json
{
  "thread_id": 104,
  "after_entry_id": 4811,
  "match_hash": "9b74c9897bac770ffc029102a200c5de5b8f3b1d6a2c4e7f8091a2b3c4d5e6f7"
}
```

Example `ReplyLookupResult`:

```json
{"ok": true, "reply": null}
```

`reply` has the fields of `ReplyResult` without `ok` and `new_version`, or is `null`.

## 8. Capabilities per osTicket version

The interface is the same for all four versions. Differences are handled inside the bridge.

| Subject | 1.18.5 | 1.17.9 | 1.18.1 | 1.16.6 |
| --- | --- | --- | --- | --- |
| All endpoints of sections 6 and 7 | yes | yes | yes | yes |
| Settings | per instance; exactly one enabled | as 1.18.5 | as 1.18.5 | per plugin |
| `unstorable_characters` | includes `°` | as 1.18.5 | without `°` | as 1.18.1 |
| Maintained by osTicket | yes | yes | no, update recommended | no, update recommended |
| `warnings` | – | – | `osticket_version_outdated` | `osticket_version_outdated` |

"Yes" is the requirement. It counts as proven when the same tests pass on all four stands. Another version answers with
the warning `osticket_version_untested`; customer replies and applying fields then stay off.

## 9. Test endpoints (never in a release)

They live in `dev-only/` with their own file [openapi-test.yaml](openapi-test.yaml). They answer `404` unless **all** hold:
the folder exists, the environment has `OSTICKET_TEST_MODE=1`, the direct connection **and** every address in
`X-Forwarded-For` are local or private, and the test key (environment variable `OSTICKET_TEST_KEY`, at least 32
characters, sent as `X-API-Key`) is right. Keys R and A do not work here, and the test key
works nowhere else. `/health` shows `test_mode: true` as soon as the first two hold.

| Endpoint | Use |
| --- | --- |
| `GET /__test__/health` | Test mode is on |
| `POST /__test__/seed` | Tickets with customer, organisation, entries, events, fields and files, articles and canned responses, with dates in the past. [contract 1.1] The times of the last message and reply that osTicket keeps for the thread follow the entries (E-29) |
| `POST /__test__/tickets/{id}/customer-message` | A customer's answer through `Ticket::postMessage`, with the normal effects (reopening). [contract 1.1] `auto_reply: true` stores it with the mail header of an automatic answer, so that `is_auto_reply` is true. [contract 1.2] `auto_kind`: `auto_reply`, `bulk`, `bounce` or `other` stores the header of that kind |
| `POST /__test__/tickets/{id}/staff-action` | Another person: `lock`, `unlock`, `assign`, `close`, `reopen`, `reply`, `edit_entry`, `merge_into`, `link`, `add_collaborator` (a second recipient, needs `email`). [contract 1.1] `delete`: deletes this one ticket of the run through osTicket's own function; afterwards it is `NOT_FOUND`. [contract 1.2] `canned_reply` (needs `template_id`): the canned response as a ticket filter posts it, without a mail |
| `GET /__test__/entries/{id}/stored` | The entry exactly as stored, and whether osTicket shows it as text or HTML |
| `GET /__test__/runs/{run_id}` | Everything a run created |
| `DELETE /__test__/runs/{run_id}` | Deletes exactly that, through osTicket's own functions |

Every object of a run carries `run_id`: e-mail addresses end in `@<run_id>.example.test`, articles and canned responses
begin with it in the title. Other addresses are refused, so a test can neither write to a real person nor delete a
foreign ticket.

**What these endpoints must not prove.** Whether a run changed anything else is not asked of the plugin under test. The
test runner reads the database of the stand directly with a read-only account, and the mails from the mail catcher's own
interface, before and after the run. Faults (timeouts, `429`, broken answers) belong to the emulator of
`adapter-osticket`.

## 10. Rules for the code

- Forbidden outside `dev-only/`: `DROP`, `TRUNCATE`, `DELETE`, direct `INSERT` or `UPDATE` on osTicket tables, `eval`,
  `exec`, `shell_exec`, `system`, `unserialize`.
- Reads are plain `SELECT` statements with grouped results, in one class that can do nothing else, or osTicket's own
  classes for a single object. The number of queries for a page of tickets does not grow with the page.
- Logs contain request id, endpoint, status, duration and ids. Never texts, names, addresses, keys or stack traces.
- The release contains no `dev-only/`, `tests/` or `.github/`, but `LICENSE`, `README.md` and a checksum.
- No code from osTicket or from other plugins is copied.

## 11. Changes to the first draft

| Before | Now | Reason |
| --- | --- | --- |
| Script `api/ai-bridge.php` | Routes through the `api` signal | A script would be a file outside the plugin |
| `Authorization: Bearer` or `X-API-Key` | Only `X-API-Key` | Some web servers do not pass `Authorization` to PHP |
| One key | Two keys | ADR-013 |
| `/changes` by `(updated, ticket_id)` | Sweep over entries, events and updates | A note does not change `updated` |
| Version from `updated` and the last entry | Hash without `updated` | A staff lock changes `updated` |
| Version check before the search for the correlation id | Search first | Otherwise a repeat after success fails with `STALE_CONTEXT` |
| `/tickets/{id}/bundle`, `/notes/by-correlation/{id}` | `/tickets/{id}` with pages, `/note-marks` | Long threads; all marks in one request |
| `update_metadata` only as a stub | Dry run on, apply built and off | Owner decision, 2026-12-23 |
| Emoji kept; HTML Purifier | Replaced and reported; htmLawed | What osTicket really does |
| `limit` silently corrected | Refused | A wrong value should be noticed |
| `/reply-context` only with key A | Both keys, names only with key A | The core prepares a reply in the process that has only key R |
| Test cleanup of any ticket by its id | Cleanup of one run | No foreign ticket can be deleted |
