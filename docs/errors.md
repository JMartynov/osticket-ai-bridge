# When the plugin does not work

The list of error codes and warnings. By what you see, step by step: [troubleshooting.md](troubleshooting.md).

For the administrator of osTicket. Installed with `setup.php`? Then start with `sudo php setup.php check`: it names most of these points and
says what to do. Errors on the side of Claude: [guide of the
core](https://github.com/JMartynov/support-agent-core/blob/main/docs/errors.md).

## The quick test

Call the plugin with the reading key, from the computer that uses it:

```sh
curl -H "X-API-Key: $KEY" https://<your osTicket>/api/ai-bridge/v1/health
```

| You get | It means |
| --- | --- |
| JSON with `"ok": true` | It works. Look at `warnings` in it, [below](#warnings-of-health) |
| JSON with an `error_code` | The plugin is there and refuses you: see the next table |
| A page of osTicket, or 404 without JSON | The plugin is not reached. Is it active? Try the longer address `/api/http.php/ai-bridge/v1/health` |
| 500 or an empty page | A fault in PHP. Look for `ai-bridge` in the PHP error log |

## Refused

| `error_code` | Why | What helps |
| --- | --- | --- |
| `UNAUTHORIZED` | The key is missing or wrong | Enter a new key as the "next" key, switch the client, then move it |
| `FORBIDDEN_IP` | The address of the caller is not on the list. An empty list means nobody | Look into the log of the web server for the address and add it |
| `HTTPS_REQUIRED` | The call came over `http://`, or osTicket does not know that a proxy before it handles HTTPS | `https://`. With a proxy: `TRUSTED_PROXIES` in `ost-config.php`, never `*` |
| `KEY_NOT_ALLOWED` | There are two keys, and this one is for other calls | Use the reading key for reading and notes, the other one for approved actions |
| `FEATURE_DISABLED` for every call | The bot account is missing or locked, or two instances of the plugin are active | Unlock the account. Keep exactly one active instance |
| `FEATURE_DISABLED` for replies or changes | They are off, as after the installation | Switch them on only if it is meant |
| `NOT_FOUND` | It does not exist, or the bot account may not see its department. The two are not told apart on purpose | Admin Panel > Agents > the bot > Access |
| `RATE_LIMITED` | The web server limits the calls | Wait, or change the limit for this address |

## Not written

Look at the field `stored`. **`no`** means that certainly nothing was written. **`unknown`** means: look into the ticket, and do not
repeat the call blindly.

| `error_code` | Why | What helps |
| --- | --- | --- |
| `STALE_CONTEXT` | Somebody changed the ticket after it was read | Read again, then decide again |
| `BUSY` | Another call works on this ticket, or two text searches are running already | Wait the seconds in the header `Retry-After` |
| `REPLY_NOT_POSSIBLE`, `ACTION_NOT_POSSIBLE` | osTicket or a setting does not allow it here | `reasons` names it. [All reasons](api-contract.md) |
| `TEXT_NOT_STORABLE` | osTicket would silently change a character | Leave out the characters in `reasons` |
| `INTERNAL_ERROR` | A fault in PHP or the database | PHP error log |

## A wrong request

`INVALID_REQUEST`, `METHOD_NOT_ALLOWED`, `VALIDATION_ERROR` and `PAYLOAD_TOO_LARGE` mean that the client sent something the plugin does not
know. With the finished client this happens only if the versions do not fit: install both from the same release. `SEARCH_TIMEOUT`: a search
took more than five seconds; use rarer words.

## Warnings of `/health`

| Warning | What it means | What helps |
| --- | --- | --- |
| `bot_role_can_delete` | The bot account may delete tickets. The plugin never does, but the right is not needed | Take it from the role |
| `allowed_ips_any` | Every address may call | Name single addresses |
| `proxy_not_declared` | A proxy stands before osTicket, so all callers look the same | `TRUSTED_PROXIES` |
| `intl_missing` | PHP has no `intl`; some characters are refused | Install `php-intl`, restart the web server |
| `tables_without_transactions` | A write that stops halfway could leave a part behind | Convert the tables to InnoDB, after a backup |
| `osticket_version_untested` | Nobody has tried this version | Use only a copy |
| `osticket_version_outdated` | It has known security problems | Update osTicket |

## The settings page does not save

Two instances of the plugin, or one that is not active, are the usual reason. There must be exactly **one** active instance, and the plugin
itself must be active too.

## Reporting an error

Open an [issue](https://github.com/JMartynov/osticket-ai-bridge/issues/new/choose) with the `error_code`, the versions of osTicket and PHP,
and what you
did. Never send a key, the address of your server, a name of a customer or the text of a real ticket. A security problem goes the way in
[SECURITY.md](../SECURITY.md).
