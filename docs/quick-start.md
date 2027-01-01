# Quick start

From nothing to a first note in a ticket. Use a test copy of osTicket. If you want Claude to work with it, take the
[installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/quick-start.md): it does all of this for you.

No osTicket at hand? The [emulator](https://github.com/JMartynov/adapter-osticket/blob/main/docs/emulator.md) in adapter-osticket answers
like this plugin, without PHP.

## 1. Install the plugin

Follow [installation.md](installation.md). You then have the address of osTicket and a **reading key**. `setup.php` prints both inside
one connection code for the installer. For calls with `curl`, the way by hand is easier, because you make the key yourself.

Put both into variables (made-up values here). The commands are for bash. On Windows use Git Bash: in Windows PowerShell 5.1, `curl` is another command.

```bash
export BRIDGE=https://helpdesk.example.com/api/ai-bridge/v1
read -rs KEY        # paste the key and press Enter; it is not shown and not in the history
```

## 2. Ask whether it works

```bash
curl -H "X-API-Key: $KEY" $BRIDGE/health
```

The answer, shortened:

```json
{
  "ok": true,
  "contract": "1.3",
  "bridge_version": "1.3.0",
  "osticket_version": "1.18.5",
  "key": "reading",
  "capabilities": {"notes": true, "customer_replies": false, "apply_fields": []},
  "articles": {"public": 12, "internal": 3},
  "warnings": []
}
```

- `"ok": true`: the address, the key and your network address are right.
- `"notes": true`: the bot account is set up too.
- `warnings`: should be empty. [What each one means](errors.md#warnings-of-health).

No JSON, or `"ok": false`? See [troubleshooting.md](troubleshooting.md).

## 3. Find a ticket

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" \
  -d '{"state": "open", "limit": 1}' $BRIDGE/tickets/search
```

```json
{"ok": true, "items": [{"ticket_id": 104, "number": "482913", "subject": "Cannot connect after the update", "state": "open"}],
 "next_cursor": "eyJ2IjoyLCJwIjpbXX0", "has_more": true, "search": null}
```

An empty list although there are tickets: the bot account has no access to their department.
`ticket_id` is the number inside osTicket; `number` is the one that people see. The addresses use `ticket_id`.

## 4. Read its version

```bash
curl -H "X-API-Key: $KEY" $BRIDGE/tickets/104/version
```

```json
{"ok": true, "ticket_id": 104, "version_token": "v1-1111111111111111", "changed_at": "2026-12-23T09:10:44Z"}
```

`version_token` is a fingerprint of the ticket. It changes when somebody writes or changes something.

## 5. Write an internal note

Take the token from step 4. `correlation_id` is a name that you choose for this one note.

```bash
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" -d '{
  "body": "FAKE note of the quick start",
  "correlation_id": "quickstart-0001",
  "expected_version": "v1-1111111111111111",
  "title": "Test"
}' $BRIDGE/tickets/104/notes
```

```json
{"ok": true, "note_id": 4812, "ticket_id": 104, "correlation_id": "quickstart-0001", "already_existed": false,
 "text_changed": false, "new_version": "v1-2222222222222222", "created_at": "2026-12-23T09:15:02Z"}
```

Look into the ticket in osTicket: the note is there, and the customer did not get anything. Send the same command again: the
answer now has `"already_existed": true`, and there is still one note. If somebody changed the ticket since step 4, you get
`STALE_CONTEXT` instead: read again, then write.

## Next

- Every address with an example: [api.md](api.md)
- Every setting: [configuration.md](configuration.md)
- How it works inside: [how-it-works.md](how-it-works.md)

The answers on this page are the examples of the [contract](api-contract.md), shortened.
