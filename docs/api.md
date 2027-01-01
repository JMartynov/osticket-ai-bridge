# The API in short

Every address of the plugin, with one example each. The exact rules, all fields and all limits are in the
[contract](api-contract.md); programs can read [openapi.yaml](openapi.yaml). The list comes from
[`api/endpoints.php`](../include/plugins/ai-bridge/api/endpoints.php).

## Before the first call

The examples use three variables. Host and keys are made up. The commands are for bash. On Windows use Git Bash: in Windows PowerShell 5.1, `curl` is another command.

```bash
BRIDGE=https://helpdesk.example.com/api/ai-bridge/v1
KEY=FAKE_reading_key_0123456789_0123456789_0123456789      # the reading key
ACTION=FAKE_action_key_0123456789_0123456789_0123456789    # the action key; most programs never need it
```

- If the short address gives a page of osTicket, use `https://helpdesk.example.com/api/http.php/ai-bridge/v1`. It always works.
- Every call needs the header `X-API-Key`. Every `POST` also needs `Content-Type: application/json`.
- Your address must be on the [list of allowed addresses](configuration.md#access), and the call must use HTTPS.
- Every JSON answer has `"ok": true` or `"ok": false` with an [`error_code`](errors.md).
- Times are in UTC, for example `2026-12-23T09:15:02Z`. Ids are positive whole numbers.
- An unknown field in a request is refused, not ignored.
- Lists take `limit` from 1 to 100, 50 if you leave it out. If `has_more` is true, ask for the next page.

**Two keys.** The *reading key* reads and writes internal notes. The *action key* is only for replies to customers and changes of
fields that a person approved. Both parts are off after the installation.

## Overview

| Address | Key | What it does |
| --- | --- | --- |
| [`GET /health`](#get-health) | both | Does it work, and what is switched on? |
| [`GET /changes`](#get-changes) | reading | Which tickets changed since the last time? |
| [`GET /tickets`](#get-tickets) | reading | The id for a visible ticket number |
| [`POST /tickets/search`](#post-ticketssearch) | reading | List and search tickets |
| [`POST /tickets/search/counts`](#post-ticketssearchcounts) | reading | Count tickets per status |
| [`GET /tickets/{id}`](#get-ticketsid) | reading | One ticket with its newest messages |
| [`GET /tickets/{id}/entries`](#get-ticketsidentries) | reading | Older messages |
| [`GET /tickets/{id}/version`](#get-ticketsidversion) | reading | Did the ticket change? |
| [`GET /tickets/{id}/events`](#get-ticketsidevents) | reading | Transfers, assignments, changes of the status |
| [`GET /tickets/{id}/note-marks`](#get-ticketsidnote-marks) | reading | Which notes did the plugin write? |
| [`GET /tickets/{id}/history`](#get-ticketsidhistory) | reading | Other tickets of the same customer |
| [`GET /attachments/{id}`](#get-attachmentsid) | reading | One attachment |
| [`GET /knowledge`](#get-knowledge) | reading | FAQ articles |
| [`GET /templates`](#get-templates) | reading | Canned responses |
| [`GET /directory`](#get-directory) | reading | Departments, teams, statuses, priorities |
| [`POST /tickets/{id}/notes`](#post-ticketsidnotes) | reading | Write an internal note |
| [`POST /tickets/{id}/metadata`](#post-ticketsidmetadata) | both for a try, action to apply | Change status, priority, department or assignee |
| [`POST /tickets/{id}/reply-context`](#post-ticketsidreply-context) | both | What a person must see before approving a reply |
| [`POST /tickets/{id}/replies`](#post-ticketsidreplies) | action | Send an approved reply to the customer |
| [`POST /tickets/{id}/replies/lookup`](#post-ticketsidreplieslookup) | action | Was this reply stored already? |

There is **no** address that deletes anything or creates a ticket.

## Reading

### GET /health

```bash
curl -H "X-API-Key: $KEY" $BRIDGE/health
```

Look at `capabilities` (what is possible), `warnings` ([their meaning](errors.md#warnings-of-health)) and `articles` (public and internal
ones). It also answers when no bot account is set; `capabilities.notes` is then false.

### GET /changes

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/changes?since=2026-12-23T00:00:00Z&limit=50"
curl -H "X-API-Key: $KEY" "$BRIDGE/changes?cursor=eyJ2IjoxLCJlIjo0ODEyfQ"
```

Start with `since`, or with nothing to get everything. After that always send the `next_cursor` of the last answer. A ticket can come
twice, but none is lost; compare `version_token`. `since` and `cursor` together are refused.

### GET /tickets

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets?number=482913"
```

The answer is a list, because osTicket does not promise that a number is unique.

### POST /tickets/search

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" \
  -d '{"text": "connection refused", "state": "open", "limit": 20}' $BRIDGE/tickets/search
```

All fields are optional: `number`, `text`, `state`, `status_ids`, `department_ids`, `staff_id`, `unassigned`, `overdue`, `created_from`,
`created_to`, `contact_from`, `contact_to`, `sort`, `limit` (1 to 50, otherwise 20) and `cursor`. `{}` lists all visible tickets.
It is a `POST` so that the text you search for does not land in the log of the web server. Internal notes are not searched.
[All rules of the search](api-contract.md#post-ticketssearch-key-r-contract-11).

### POST /tickets/search/counts

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" \
  -d '{"state": "open"}' $BRIDGE/tickets/search/counts
```

Takes the filters of the search, without `sort`, `limit` and `cursor`.

### GET /tickets/{id}

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets/104?limit=50"
```

The ticket, facts about the customer, and its newest messages, oldest first. Names and mail addresses of people are not sent as fields,
but a message can contain them. `older_entries_omitted` says how many messages are missing.

### GET /tickets/{id}/entries

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets/104/entries?before=4811&limit=50"
```

Messages with an id below `before`.

### GET /tickets/{id}/version

```bash
curl -H "X-API-Key: $KEY" $BRIDGE/tickets/104/version
```

`version_token` is a fingerprint of the ticket. You need it to write.

### GET /tickets/{id}/events

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets/104/events?after=900&limit=50"
```

What happened, in order. `after` is an event id; `since` is a time. osTicket never stores the old status, so it is `null`.

### GET /tickets/{id}/note-marks

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets/104/note-marks?correlation_id=AIB1-20261223-abc123"
```

Without `correlation_id` you get all marks. An unknown one gives an empty list.

### GET /tickets/{id}/history

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/tickets/104/history?limit=20"
```

Other tickets of the same customer, then of the same organisation. Only those that the bot account may see.

### GET /attachments/{id}

```bash
curl -H "X-API-Key: $KEY" -o log.txt $BRIDGE/attachments/77
```

The id is in the ticket, at a message or under `form_attachments`. This is the only answer that is not JSON when it succeeds.

### GET /knowledge

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/knowledge?limit=50"
```

For the next page add `after` with the last `faq_id` you have; `since` is a time. `visibility` is `public` only if the article **and** its
category are public.

### GET /templates

```bash
curl -H "X-API-Key: $KEY" "$BRIDGE/templates?limit=50"
```

For the next page add `after` with the last `template_id` you have. Variables such as `%{ticket.number}` stay as they are.

### GET /directory

```bash
curl -H "X-API-Key: $KEY" $BRIDGE/directory
```

Use it to translate ids into names, and to see which departments each member of staff may read. People are only ids.

## Writing

Every answer to a `POST` that failed has `stored`. **`no`**: certainly nothing was written. **`unknown`**: look into the ticket, and do
not simply send it again.

### POST /tickets/{id}/notes

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" -d '{
  "body": "Checked the log. The host is not reachable.",
  "correlation_id": "AIB1-20261223-abc123",
  "expected_version": "v1-1111111111111111",
  "title": "AI agent"
}' $BRIDGE/tickets/104/notes
```

- `correlation_id`: 8 to 128 characters, your own name for this note. Sent twice, the note is still written once.
- `expected_version`: from `/version`. The field must be there. `null` switches the check off.
- `title` is optional.

The customer sees nothing, and nobody gets a mail.

### POST /tickets/{id}/metadata

First a try, which changes nothing:

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" -d '{
  "mode": "dry_run",
  "expected_version": "v1-1111111111111111",
  "correlation_id": "AIB1-20261223-def456",
  "set": {"status_id": 3}
}' $BRIDGE/tickets/104/metadata
```

`changes` shows what would happen, `refused` what is not possible. To apply it, send `"mode": "apply"` with the action key, and add
`expected_from` (the present values) and `not_after` (until when the approval is valid):

```bash
curl -H "X-API-Key: $ACTION" -H "Content-Type: application/json" -d '{
  "mode": "apply",
  "expected_version": "v1-1111111111111111",
  "correlation_id": "AIB1-20261223-def456",
  "set": {"status_id": 3},
  "expected_from": {"status_id": 1},
  "not_after": "2026-12-23T09:30:00Z"
}' $BRIDGE/tickets/104/metadata
```

Each field must be [switched on](configuration.md#approved-actions). The plugin cannot see whether a person approved it. That is the duty of
the program that holds the action key.

### POST /tickets/{id}/reply-context

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" \
  -d '{"own_notes": [4812]}' $BRIDGE/tickets/104/reply-context
```

Gives `context_token`, a fingerprint of the whole conversation, the recipient and the sender. With the action key it also shows the
recipient, the sender and the subject, for the screen of the person who approves. Nothing is sent.

### POST /tickets/{id}/replies

**This sends a mail to the customer.** It is off after the installation.

```bash
curl -H "X-API-Key: $ACTION" -H "Content-Type: application/json" -d '{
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
}' $BRIDGE/tickets/104/replies
```

All fields are required. The values come from `reply-context`. If anything changed since then, you get `STALE_CONTEXT` and nothing is
sent. `delivery` is always `unknown`, because osTicket does not say whether the mail arrived.

### POST /tickets/{id}/replies/lookup

```bash
curl -H "X-API-Key: $ACTION" -H "Content-Type: application/json" -d '{
  "thread_id": 104,
  "after_entry_id": 4811,
  "match_hash": "9b74c9897bac770ffc029102a200c5de5b8f3b1d6a2c4e7f8091a2b3c4d5e6f7"
}' $BRIDGE/tickets/104/replies/lookup
```

Use it after a lost connection instead of sending again. `"reply": null` means that no such reply is stored.
[How the hash is made](api-contract.md#post-ticketsidreplieslookup-key-a).

## Only on test servers

The addresses below `/__test__/` make and delete made-up tickets. They are never in a release and answer `404` unless the server is
prepared for tests. They are described in the [contract, section 9](api-contract.md#9-test-endpoints-never-in-a-release).
