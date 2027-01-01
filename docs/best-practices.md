# Best practices in this project

This page shows which practices of product development the plugin follows, why, and where you can see them in the code.
The plugin lives inside osTicket, next to real tickets, so most practices here are about doing little and doing it
safely. What the drafts and approvals are for is explained in [the page of the
core](https://github.com/JMartynov/support-agent-core/blob/main/docs/best-practices.md). Every code excerpt is copied
from this repository.

The **client** is the program that calls the plugin, normally
[adapter-osticket](https://github.com/JMartynov/adapter-osticket/blob/main/README.md). The tests in this repository need
only PHP. The tests on a real osTicket in Docker are in adapter-osticket; their links lead there.

| Practice | What it means here | Main file |
| --- | --- | --- |
| [1. Two kinds of keys, and only their fingerprints are stored](#1-two-kinds-of-keys-and-only-their-fingerprints-are-stored) | One key reads and writes notes, the other one sends and changes. osTicket stores no key. | [`keys.php`](../include/plugins/ai-bridge/lib/keys.php) |
| [2. Closed after the installation](#2-closed-after-the-installation) | Without settings, nobody can call, nothing is sent and nothing is changed. | [`router.php`](../include/plugins/ai-bridge/api/router.php) |
| [3. Believe only the proxy that you know](#3-believe-only-the-proxy-that-you-know) | A header that says "this was HTTPS" counts only from a listed proxy. | [`network.php`](../include/plugins/ai-bridge/lib/network.php) |
| [4. Own SQL can only read](#4-own-sql-can-only-read) | The plugin has one place for its own queries, and this place accepts only SELECT. | [`db.php`](../include/plugins/ai-bridge/lib/db.php) |
| [5. Refuse what you do not know](#5-refuse-what-you-do-not-know) | A field that the contract does not name is an error, and the contract is a tested document. | [`input.php`](../include/plugins/ai-bridge/lib/input.php) |
| [6. After the start of a write, "no" is not allowed](#6-after-the-start-of-a-write-no-is-not-allowed) | If something fails after osTicket was asked to write, the answer says "unknown". | [`write.php`](../include/plugins/ai-bridge/lib/write.php) |
| [7. The same request twice makes one note](#7-the-same-request-twice-makes-one-note) | Each note has a mark. Under a lock, the plugin looks for the mark first. | [`notes.php`](../include/plugins/ai-bridge/lib/notes.php) |
| [8. Never more searches than the helpdesk can carry](#8-never-more-searches-than-the-helpdesk-can-carry) | A search takes a place. Without a free place the answer is "busy" at once. | [`db.php`](../include/plugins/ai-bridge/lib/db.php) |
| [9. The server checks the approval again](#9-the-server-checks-the-approval-again) | The client sends what the person saw. If one part is different now, nothing goes out. | [`replies.php`](../include/plugins/ai-bridge/lib/replies.php) |
| [10. Say all reasons at once, in words for a program](#10-say-all-reasons-at-once-in-words-for-a-program) | A change that is not possible is refused as a whole, with a code for every reason. | [`change_check.php`](../include/plugins/ai-bridge/lib/change_check.php) |
| [11. A log that may be read by others](#11-a-log-that-may-be-read-by-others) | The log has the address of the plugin, the result and the time, but no text, name or key. | [`log.php`](../include/plugins/ai-bridge/lib/log.php) |
| [12. A release is built by one job and published by another](#12-a-release-is-built-by-one-job-and-published-by-another) | The job that may write gets only finished files and runs no script of the repository. | [`release.yml`](../.github/workflows/release.yml) |

## 1. Two kinds of keys, and only their fingerprints are stored

**What it means.** The porter knows your face, but has no copy of your passport. A hash is such a fingerprint: you can
compare it, but you cannot make the key from it.

**Why.** A backup of the database would contain working keys. And with one key for everything, a stolen reading key
could send mails to customers.

**How it is done here.** The comparison:

From [`include/plugins/ai-bridge/lib/keys.php`](../include/plugins/ai-bridge/lib/keys.php):

```php
    public static function match(string $presented, array $stored): ?string
    {
        $known = array_merge(...array_values($stored));
        $known = array_filter($known, static fn ($hash) => preg_match('/^sha256:[0-9a-f]{64}\z/', (string) $hash));
        if (!self::isStrong($presented) || count(array_unique($known)) !== count($known)) {
            return null;
        }
        $found = null;
        foreach ($stored as $kind => $hashes) {
            foreach ($hashes as $hash) {
                if (in_array($hash, $known, true) && hash_equals($hash, self::hash($presented))) {
                    $found = $kind;
                }
            }
        }
        return $found;
    }
```

The result is the kind of the key, not "yes". Each address says which kinds it accepts. `hash_equals` takes the same
time for every wrong key, so nobody can guess it letter by letter. Keys that are weak or stored twice are refused.

**Proof.** The cases "a key matches only its own kind" and "the stored hash is not a key" in
[`run.php`](../tests/unit/run.php), and on a real osTicket
[`test_each_key_opens_only_its_own_endpoints`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_access.py).

**Limits.** A hash does not help if the key itself is copied from the client's computer. Then the key must be changed;
there is a second place for the next key, so that this needs no break.

## 2. Closed after the installation

**What it means.** A new door is delivered locked. You decide who gets a key.

**Why.** People install something to look at it and forget it. Everything that is open by default stays open.

**How it is done here.** Each call passes the same gates, always in this order:

From [`include/plugins/ai-bridge/api/router.php`](../include/plugins/ai-bridge/api/router.php):

```php
    private function product(string $path, string &$name): array
    {
        $settings = new Settings($this->configs[0]);
        $this->checkCaller($settings);
        $key = Keys::match((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''), $settings->keys())
            ?? throw new ApiError('UNAUTHORIZED');
        list($endpoint, $id) = Endpoints::find($path);
        $name = $endpoint['name'];
        self::checkMethod($endpoint['method']);
        if (!in_array($key, $endpoint['keys'], true)) {
            throw new ApiError('KEY_NOT_ALLOWED');
        }
        if (count($this->configs) !== 1) {
            throw new ApiError('FEATURE_DISABLED');
        }
        return (new Endpoints($settings, Bot::find($settings), $key))
            ->call($name, $id, static fn () => new Input($endpoint['method'] === 'POST' ? self::json() : $_GET));
    }
```

First the address of the caller and HTTPS, then the key, then whether this key may use this address of the plugin. Empty
settings mean "nobody". Replies and field changes need a switch of their own. Things that the plugin never offers, such
as deleting tickets, are listed in [`api-contract.md`](api-contract.md).

**Proof.**
[`test_a_missing_or_wrong_key_learns_nothing`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_access.py),
[`test_only_listed_addresses_and_https`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_access.py),
[`test_replies_are_off_after_installation`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_replies.py)
and
[`test_after_installation_only_a_dry_run_works`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py).

**Limits.** An administrator can open more than is good, for example with `*` as the allowed address. The plugin then
warns, but it obeys.

## 3. Believe only the proxy that you know

**What it means.** "The boss has allowed it" counts if the boss's assistant says it, not if a visitor does.

**Why.** Behind a proxy, osTicket sees plain HTTP, and the proxy adds a note "it was HTTPS". Anybody can write such a
note into a request.

**How it is done here.** The check:

From [`include/plugins/ai-bridge/lib/network.php`](../include/plugins/ai-bridge/lib/network.php):

```php
    public static function isHttps(array $server, string $peer, array $proxies): bool
    {
        $own = strtolower((string) ($server['HTTPS'] ?? ''));
        if ($own !== '' && $own !== 'off') {
            return true;
        }
        return strtolower(trim((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https'
            && !self::trustsEverybody($proxies) && self::contains($proxies, $peer);
    }
```

The header is used only if the direct caller is in osTicket's own list of trusted proxies. A list that trusts everybody
is treated as no list.

**Proof.** The case "the header for HTTPS counts only from a trusted proxy" in [`run.php`](../tests/unit/run.php), and
[`test_behind_a_declared_proxy`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_access.py).

**Limits.** The list itself belongs to the administrator of osTicket. If it names a wrong address, the plugin cannot
know.

## 4. Own SQL can only read

**What it means.** A visitor in a museum may look at everything and touch nothing. Who wants to move a picture asks the
staff.

**Why.** A plugin that writes directly into the tables skips the rules of osTicket. An update of osTicket then breaks
it, or it breaks the data.

**How it is done here.** Each query of the plugin goes through this function:

From [`include/plugins/ai-bridge/lib/db.php`](../include/plugins/ai-bridge/lib/db.php):

```php
    private static function filled(string $select, array $values): string
    {
        $parts = explode('?', $select);
        if (!preg_match('/^\s*SELECT\s/', $select) || count($parts) !== count($values) + 1) {
            throw new \LogicException('only SELECT with one value for each question mark');
        }
        $sql = array_shift($parts);
        foreach ($parts as $i => $part) {
            $sql .= self::literal($values[$i]) . $part;
        }
        return $sql;
    }
```

It refuses everything that is not a SELECT, and it needs one value for each question mark, so no text is put into a
query by hand. Notes, replies and changes use osTicket's own functions.
[`check_php_safety.sh`](../scripts/check_php_safety.sh) reads the code and refuses other ways to the database and
functions that start programs.

**Proof.** [`release_test.sh`](../tests/release_test.sh) adds forbidden lines, such as a DELETE, to a copy of the
plugin, one after the other, and expects that each is refused.
[`test_osticket_code_is_unmodified`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_zz_afterwards.py)
looks at osTicket itself after all tests.

**Limits.** The script searches for known patterns. It helps against mistakes, not against somebody who wants to hide
something.

## 5. Refuse what you do not know

**What it means.** If a form comes back with an extra line "please also delete", you ask. You do not ignore it.

**Why.** A client writes `test_onyl` instead of `test_only`. If the plugin ignores the unknown name, the client believes
that it is protected.

**How it is done here.** Each request is read name by name. At the end this function looks for the rest:

From [`include/plugins/ai-bridge/lib/input.php`](../include/plugins/ai-bridge/lib/input.php):

```php
    public function finish(): void
    {
        if (array_diff_key($this->data, $this->asked)) {
            throw new ApiError('VALIDATION_ERROR', array(), 'The request contains an unknown field.');
        }
    }
```

It is called before anything is done. [`api-contract.md`](api-contract.md) and [`openapi.yaml`](openapi.yaml) describe
every address. Statements about osTicket have the number of the experiment that confirmed them. The form for machines is
used by tests too.

**Proof.** The cases "values of a request" and "the map of changes" in [`run.php`](../tests/unit/run.php),
[`test_unknown_or_wrong_values_are_refused`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_access.py)
and
[`test_every_endpoint_of_the_contract_has_worked`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_zz_afterwards.py).

**Limits.** In the answers it is the other way round: a client must accept new fields, or no version could add
something.

## 6. After the start of a write, "no" is not allowed

**What it means.** The letter is in the box, and then you fall off your bicycle. "I did not post it" would be wrong.

**Why.** osTicket stores the note and then fails at a mail or a log line. If the plugin answers "failed", the client
sends again.

**How it is done here.** Everything that follows a write runs in this function:

From [`include/plugins/ai-bridge/lib/write.php`](../include/plugins/ai-bridge/lib/write.php):

```php
    public static function check(callable $work): mixed
    {
        self::$hasStarted = true;
        try {
            return $work();
        } catch (\Throwable $e) {
            Log::failure($e);
            throw new ApiError('INTERNAL_ERROR', array(), null, 'unknown');
        }
    }
```

The mark `$hasStarted` stays for the rest of the request. From then on every error has `stored: unknown`. Before it, the
plugin can say "no" with certainty. The client looks for the note or reply instead of repeating ([other
half](https://github.com/JMartynov/adapter-osticket/blob/main/docs/best-practices.md#4-only-one-answer-proves-that-nothing-was-stored)).

**Proof.** The case "a connection lost after the work" in [`run.php`](../tests/unit/run.php).

**Limits.** If PHP itself is stopped, there is no answer from the plugin at all. The contract says what a client must do
then.

## 7. The same request twice makes one note

**What it means.** You order by phone, the line breaks, and you call again. A good shop says "we have your order
already".

**Why.** A client that lost the answer has to ask again. Without a mark, two notes are in the ticket, and colleagues
wonder which one is right.

**How it is done here.** The start of the work, under the lock of the ticket:

From [`include/plugins/ai-bridge/lib/notes.php`](../include/plugins/ai-bridge/lib/notes.php):

```php
            $row = $this->tickets->one($ticketId);
            // Before the version check: a repeat must find its first result, which changed the version.
            $earlier = $this->find($row, $correlation);
            if ($earlier) {
                return array(200, $this->result($ticketId, $earlier, true, false));
            }
            if ($expected === null) {
                Log::add('without version check');
            } elseif ($expected !== $row['version']) {
                throw new ApiError('STALE_CONTEXT');
            }
            self::requireWritable($row);
```

The order matters. The search for the earlier note comes before the comparison of versions, because the first note has
changed the version. Without the lock, two requests at the same moment would both find nothing.

**Proof.**
[`test_the_same_id_writes_only_once`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py),
[`test_parallel_requests_with_one_id_write_one_note`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py)
and
[`test_of_two_parallel_writers_only_the_first_has_the_current_version`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py).

**Limits.** The lock works between calls of this plugin. A customer or colleague can still write in the same moment. For
replies, a message that crosses is reported.

## 8. Never more searches than the helpdesk can carry

**What it means.** A lift for six people does not take the seventh. It does not get slower for all.

**Why.** A search in long texts is hard work for the database. Ten at the same time, and the staff cannot open their
tickets. The plugin is a guest here.

**How it is done here.** The places are named locks of the database:

From [`include/plugins/ai-bridge/lib/db.php`](../include/plugins/ai-bridge/lib/db.php):

```php
    public static function withSearchPlace(int $places, callable $work): mixed
    {
        $lock = null;
        for ($place = 1; $lock === null && $place <= $places; $place++) {
            $lock = self::lock("search-$place", 0);
        }
        return self::withLock($lock
            ?? throw new ApiError('BUSY', array(), 'Too many searches at the same time. Try again in a few seconds.'), $work);
    }
```

If no place is free, nobody waits; the client may try again later. If a request ends in any way, its place is free
again. Each search also has a time limit in the database.

**Proof.**
[`test_slow_searches_are_stopped_and_leave_no_trace`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_search.py),
[`test_a_killed_request_frees_its_place`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_search.py)
and the case "the time limit belongs to the search only" in [`run.php`](../tests/unit/run.php).

**Limits.** Speed and load on a large helpdesk are not measured yet.

## 9. The server checks the approval again

**What it means.** At the bank you sign, and the bank still compares the account number.

**Why.** If only the client compares, there is time between its look and the sending. And a client with a mistake would
be believed.

**How it is done here.** Under the lock, directly before the sending:

From [`include/plugins/ai-bridge/lib/replies.php`](../include/plugins/ai-bridge/lib/replies.php):

```php
    private function requireAsApproved(int $ticketId, array $asked): void
    {
        $now = $this->current($ticketId, $asked['ownNotes']);
        if (array_intersect_key($now, $asked['wanted']) != $asked['wanted']) {
            throw new ApiError('STALE_CONTEXT');
        }
        if ($now['is_on_hold']) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('on_hold'));
        }
        if ($asked['isTestOnly'] && !TestMode::isOn()) {
            throw new ApiError('FEATURE_DISABLED');
        }
    }
```

`wanted` holds the recipient, the conversation, the last message and the version that were approved. `current` reads
them again. The function `sendLocked` in the same file then also compares the clock of the server with the end of the
approval.

**Proof.**
[`test_anything_that_changed_after_the_approval_stops_the_reply`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_replies.py)
and
[`test_parallel_requests_send_one_reply`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_replies.py).

**Limits.** The plugin cannot know whether a person really approved. It trusts the action key for that, so this key
belongs only to the command for approvals.

## 10. Say all reasons at once, in words for a program

**What it means.** A good office tells you everything that is missing in your form on the first visit, not one thing
each time.

**Why.** If a change of five fields stops at the third, the ticket is half changed. And with only the first reason, the
person tries again and again.

**How it is done here.** All reasons are collected before something is changed:

From [`include/plugins/ai-bridge/lib/change_check.php`](../include/plugins/ai-bridge/lib/change_check.php):

```php
    public function refused(\Ticket $ticket, array $row, array $to, array $set): array
    {
        $refused = array();
        foreach (array_keys($set) as $name) {
            if (!in_array(Metadata::FIELDS[$name][0], $this->settings->applyFields(), true)) {
                $refused[] = "field_not_enabled:$name";
            }
        }
        if (!$to) {
            return $refused;
        }
        $refused[] = $row['state'] === 'archived' ? 'ticket_archived' : null;
        $refused[] = Tickets::isMergedChild($row) ? 'ticket_merged' : null;
        $refused[] = $this->tickets->isLocked($row) ? 'locked' : null;
```

The result is a list of short codes such as `ticket_archived`, which the client translates. The rules are those of
osTicket's own staff panel: what the bot account could not do there, it cannot do here. A dry run gives the same list
and changes nothing.

**Proof.**
[`test_one_impossible_field_refuses_everything`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py),
[`test_what_cannot_be_applied`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py)
and
[`test_without_the_right_nothing_is_changed`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_writing.py).

**Limits.** osTicket has no function to change several fields in one step. If it fails in the middle in spite of the
check, the answer is "unknown" and a person has to look.

## 11. A log that may be read by others

**What it means.** The list at a doctor's reception says when somebody came, not which illness they have.

**Why.** Log files are copied, sent to a helpdesk and kept for years. A ticket text in there is a second, unprotected
copy.

**How it is done here.** Even an error gets only its place:

From [`include/plugins/ai-bridge/lib/log.php`](../include/plugins/ai-bridge/lib/log.php):

```php
    /** Class and place only: a message can contain values, such as a part of an SQL statement. */
    public static function failure(\Throwable $e): void
    {
        self::add(sprintf('%s in %s:%d', get_class($e), basename($e->getFile()), $e->getLine()));
    }
```

The message of an error is left out on purpose, because it can contain a part of a query with a customer's words. File
and line are enough to find the cause.

**Proof.**
[`test_the_log_has_ids_but_no_contents`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_reading.py)
and, for the connector and the plugin together,
[`test_logs_hold_no_text_address_or_key`](https://github.com/JMartynov/adapter-osticket/blob/main/tests/stand/bridge/test_connector.py).

**Limits.** osTicket and the web server write logs of their own. The plugin has no influence on them.

## 12. A release is built by one job and published by another

**What it means.** Who packs the parcels does not have the key of the shop's till.

**Why.** A build runs many programs of others. If one of them is bad and the job may also publish, it can publish
whatever it wants.

**How it is done here.** The last job of the release:

From [`.github/workflows/release.yml`](../.github/workflows/release.yml):

```yaml
  # The only job that may write. It has no copy of the repository and runs none of its scripts.
  draft:
    needs: [check, build]
    runs-on: ubuntu-latest
    timeout-minutes: 5
    permissions:
      contents: write # to create the draft release
    steps:
      - uses: actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333 # v8.0.2
        with:
          name: plugin
          path: dist
      - run: gh release create "$GITHUB_REF_NAME" dist/ai-bridge-* --draft --verify-tag --title "$GITHUB_REF_NAME" --notes "See CHANGELOG.md."
        env:
          GH_TOKEN: ${{ github.token }}
          GH_REPO: ${{ github.repository }}
```

All other jobs can only read. The result is a draft; a person publishes it. Before this, the unit tests run on PHP 8.1
to 8.4, the number of the version is compared, and the job asks whether the slow tests passed with this code.

**Proof.** [`workflow_test.sh`](../tests/workflow_test.sh) reads the workflow files. It also takes protections out of a
copy, for example a time limit, and expects that this is found.

**Limits.** There is no release yet, so this job has not done its real work so far.

## Not done or only partly done

| What | State |
| --- | --- |
| Use in a real helpdesk | Has not happened. [`not-proven-yet.md`](not-proven-yet.md) lists what nobody has tried |
| osTicket with other plugins, other languages or MySQL | Not tested. The test systems use MariaDB |
| Real delivery of mails | Not tested. The test systems catch every mail |
| Speed on a large helpdesk | Not measured |
| First release | Open |

## The same page in the other repositories

- [adapter-osticket](https://github.com/JMartynov/adapter-osticket/blob/main/docs/best-practices.md): the client of this plugin, with the tests on real osTicket.
- [support-agent-core](https://github.com/JMartynov/support-agent-core/blob/main/docs/best-practices.md): the rules, the approval and the checks of the pipeline.
- [support-agent-osticket-installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/best-practices.md): how the plugin gets onto the server and off again.
- [support-agent-osticket-template](https://github.com/JMartynov/support-agent-osticket-template/blob/main/docs/best-practices.md): your own rules and articles, tested without a model.
