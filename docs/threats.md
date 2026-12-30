# Threats and what protects against them

This page shows for each threat which control exists and which test proves it. It does not repeat how a control works: the
linked files do. "No test" means that nobody has proved it here; "accepted" means that the program does not protect
against it. `tests/threats_test.sh` checks that every named file and test **of this repository** exists.
The general threats are in the [core](https://github.com/JMartynov/support-agent-core/blob/main/docs/threats.md).

Many tests need a real osTicket. They are in
[adapter-osticket](https://github.com/JMartynov/adapter-osticket/tree/main/tests/stand/bridge) and are named here without a
link to a line; a person starts them.

| Who | What can happen | What protects | Test |
| --- | --- | --- | --- |
| Anybody in the network | They call the plugin | Only listed addresses, HTTPS, a key in each request; an empty list means nobody | adapter-osticket: `test_only_listed_addresses_and_https` |
| Somebody with the reading key | They send replies or change tickets | Two keys, each opens only its own addresses | `tests/unit/run.php::a key matches only its own kind` |
| Somebody who reads the database | They use a stored key | Only hashes are stored | `tests/unit/run.php::the stored hash is not a key` |
| A proxy with wrong settings | Everybody counts as trusted | Such a list closes the plugin | adapter-osticket: `test_a_proxy_list_that_trusts_everybody_closes_the_bridge` |
| The bot account | It shows a ticket that it may not see | Such a ticket does not exist for the caller | adapter-osticket: `test_a_ticket_the_bot_may_not_see_does_not_exist` |
| A mistake in our code | Data is deleted or changed past osTicket | Forbidden SQL and functions are refused in every pull request | `tests/release_test.sh` |
| A mistake when packing | Test addresses get into a real installation | `dev-only/` is not in the archive | `tests/release_test.sh` |
| An administrator of osTicket | They change keys, addresses or switches | They may do that: **accepted** | No test |
