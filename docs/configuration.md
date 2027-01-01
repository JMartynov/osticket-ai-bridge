# Configuration

Everything that can be set. The source is [`config.php`](../include/plugins/ai-bridge/config.php).

**Where:** in osTicket, Admin Panel > Manage > Plugins > *AI Bridge*. In osTicket 1.17 and later the fields belong to the **instance** of
the plugin; in 1.16 to the plugin itself. osTicket stores them in its database.

**When a change works:** with the next call. No restart is needed. If one field has an error, nothing is saved.

**With `setup.php`:** it fills in everything for a first test: the bot account, a reading key and the allowed addresses. All other fields
keep the values of a new installation. `--plain-http` switches off *Refuse plain HTTP*. Later,
[`new-code` and `allow`](cli.md#setupphp) change the key and the addresses. `new-code` also empties *Reading key, successor*; no other field is touched.

## Access

Without a bot account, a key and an address, nothing works.

| Field | Name in the code | Type and allowed values | After installation |
| --- | --- | --- | --- |
| Bot account | `bot_staff_id` | User name or number of an active staff account, up to 32 characters. Stored as the number | Empty: only `/health` answers, everything else is `FEATURE_DISABLED` |
| Reading key | `reading_key` | A key, [see below](#keys) | Empty: no call is accepted with it |
| Reading key, successor | `reading_key_next` | A key | Empty |
| Allowed addresses | `allowed_ips` | Addresses or networks such as `192.0.2.10, 198.51.100.0/24`, IPv4 or IPv6, separated by commas, up to 1000 characters. `*` means everybody and gives a warning in `/health` | Empty: nobody |
| Refuse plain HTTP | `require_https` | On or off | On |

- **Bot account:** the plugin sees exactly the tickets that this account may see. Give it only the departments and permissions it needs,
  never the right to delete.
- **Allowed addresses:** the address that the *server* sees, not the one that the computer itself shows. Behind a proxy, read
  [below](#behind-a-reverse-proxy) first.

## Reading

Names of fields are those in Admin Panel > Manage > Forms, in the column *Variable*, separated by commas.

| Field | Name in the code | Type and allowed values | After installation |
| --- | --- | --- | --- |
| Readable fields | `custom_fields` | Names of fields of the ticket, the customer and the organisation, up to 1000 characters | Empty: none of them is read |
| VIP field | `vip_field` | Name of one field of the customer or the organisation that marks an important customer, up to 64 characters | Empty: `is_vip` is unknown |
| Hold field | `hold_field` | Name of one field of the ticket that says "nothing may happen here", for example for a legal reason, up to 64 characters | Empty |
| Largest attachment in MB | `max_attachment_mb` | Whole number from 1 to 100 | 25 |

- A filled field that is not in *Readable fields* is only counted (`fields_omitted`), without its name.
- VIP and hold fields count as "yes" unless they are empty, `0`, `no`, `false` or `off`.
- Setting or removing the hold field changes the version of tickets. An approval that was given before is then refused once.

## Approved actions

Everything here is off after the installation. Each part needs the action key, and a person who approved the action in the calling program.
The plugin cannot check whether somebody approved it.

| Field | Name in the code | Type and allowed values | After installation |
| --- | --- | --- | --- |
| Action key | `action_key` | A key, different from all others | Empty |
| Action key, successor | `action_key_next` | A key | Empty |
| Customer replies | `customer_replies` | On or off. Works only if *Hold field* names an existing field of the ticket | Off |
| Change status | `apply_status` | On or off. Only to statuses of the kind open or closed | Off |
| Change priority | `apply_priority` | On or off | Off |
| Change department | `apply_department` | On or off | Off |
| Assign to a person | `apply_staff` | On or off | Off |
| Assign to a team | `apply_team` | On or off | Off |

- With an osTicket version that was not tested, these parts stay off, whatever is ticked.
- The role of the bot account needs the matching permission of osTicket as well: reply, close, edit, transfer or assign.
- The connector has switches of its own. Only what is on in both places works:
  [settings of adapter-osticket](https://github.com/JMartynov/adapter-osticket/blob/main/docs/configuration.md).

## Keys

Make each key outside of osTicket:

```bash
openssl rand -hex 32
```

- 43 to 128 characters of `A-Z a-z 0-9 _ -`, with at least 10 different ones.
- All keys must be different.
- Only the SHA-256 hash is stored, and shown afterwards as `sha256:…`. Nobody can read the key again in osTicket.

**Change a key without a break:**

1. Enter the new key in the *successor* field and save. Both keys work now.
2. Give the new key to the calling program.
3. Move the new key up: enter it in the normal field, empty the successor field, and save.

## Messages when saving

| Message | What to do |
| --- | --- |
| `Bot account: no active staff account with this name or number.` | Look in Admin Panel > Agents: is the account there, and not locked? |
| `A key needs 43 to 128 characters of A-Z a-z 0-9 _ - and must be random.` | Use `openssl rand -hex 32` |
| `All keys must be different.` | Two fields have the same key. Make a new one, or empty the successor field |
| `Allowed addresses: this is no address or network.` | Names of computers are not allowed, only addresses |
| `Largest attachment: enter a number from 1 to 100.` | A whole number without "MB" |

## Settings outside of the page

| What | Where | Meaning |
| --- | --- | --- |
| `TRUSTED_PROXIES` | `include/ost-config.php` of osTicket | The addresses of your reverse proxy, see below. Empty after the installation of osTicket |
| `SECRET_SALT` | The same file | Random secret of osTicket. The plugin makes the id of the installation and the conversation tokens from it. Never change it for the plugin |
| `OSTICKET_TEST_MODE`, `OSTICKET_TEST_KEY` | Environment of the web server | Only on test servers, and only with the folder `dev-only`. `1`, and a key of at least 32 characters. Never set them on a helpdesk |
| `SSH_CLIENT` | Environment of `setup.php` | Set by SSH. The script proposes this address as the allowed one. `sudo` normally removes it |

### Behind a reverse proxy

A reverse proxy is a server in front of osTicket that receives the calls first. Without this setting the plugin sees only the proxy, and
then
the list of allowed addresses protects nothing.

- Set `TRUSTED_PROXIES` to the addresses of the proxy. Never to `*` or a very large network: the plugin then refuses every call with
  `FORBIDDEN_IP`.
- The proxy must replace the header `X-Forwarded-Proto` and append the caller to `X-Forwarded-For`.
- `/health` warns with `proxy_not_declared` if it sees such a header without the setting.

### Limit of calls in the web server

The plugin does not count calls. A limit in the web server stops people from guessing keys. An example for Nginx is in the
[contract, section 4](api-contract.md#limits).

## Files

| File | Who writes it | Contents |
| --- | --- | --- |
| `include/plugins/ai-bridge/` | You, or `setup.php` | The program. No settings, no key |
| `include/plugins/ai-bridge/.setup.json` | `setup.php` | What the script made, so that `remove` finds it. No key |
| `setup.log` next to `setup.php` | `setup.php` | Steps and errors of the script. No key |
| The error log of PHP | The plugin | One line for each call: [how to read it](troubleshooting.md#read-the-log) |
