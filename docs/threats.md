# Threats and what protects against them

This page shows for each threat which control exists and which test proves it. It does not repeat how a control works: the
linked files do. "No test" means that nobody has proved it here; "accepted" means that the program does not protect
against it. `tests/threats_test.sh` checks that every named file and test **of this repository** exists.
The general threats are in the [core](https://github.com/JMartynov/support-agent-core/blob/main/docs/threats.md).

Many tests need a real osTicket. They are in
[adapter-osticket](https://github.com/JMartynov/adapter-osticket/tree/main/tests/stand/bridge) and are named here without a
link to a line; a person starts them.

On 2026-12-30 the main protections of each line with a test were taken out, one at a time, and at least one test named in
that line failed. Where two protections cover the same case, it may fail only when both are missing. A part
of a line that no named test covers has not been tried. A new line needs the same trial.

| Who | What can happen | What protects | Test |
| --- | --- | --- | --- |
| Anybody in the network | They call the plugin | Only listed addresses, HTTPS, a key in each request; an empty list means nobody | adapter-osticket: `test_only_listed_addresses_and_https`, adapter-osticket: `test_a_missing_or_wrong_key_learns_nothing` |
| Somebody with the reading key | They send replies or change tickets | Two keys, each opens only its own addresses | `tests/unit/run.php::a key matches only its own kind`, adapter-osticket: `test_each_key_opens_only_its_own_endpoints` |
| Somebody who reads the database | They use a stored key | Only hashes are stored | `tests/unit/run.php::the stored hash is not a key`, adapter-osticket: `test_settings_store_only_hashes_and_refuse_bad_keys` |
| A proxy with wrong settings | Everybody counts as trusted | Such a list closes the plugin | adapter-osticket: `test_a_proxy_list_that_trusts_everybody_closes_the_bridge` |
| The bot account | It shows a ticket that it may not see | Such a ticket does not exist for the caller | adapter-osticket: `test_a_ticket_the_bot_may_not_see_does_not_exist` |
| A mistake in our code | Data is deleted or changed past osTicket | Forbidden SQL and functions are refused in every pull request | `tests/release_test.sh` |
| A mistake when packing | Test addresses get into a real installation | `dev-only/` is not in the archive | `tests/release_test.sh` |
| A mistake in our code | A plugin with a syntax error is released | The release waits for the syntax check and the unit tests with every PHP version | `tests/workflow_test.sh` |
| Somebody who changes a script or an action of the build | It changes releases on GitHub | Only the last job may write; it runs nothing of the repository. The archive itself can still be changed by the build: a person looks at the draft | `tests/workflow_test.sh` |
| A mistake in the setup script | It changes data past osTicket, or a new osTicket version in a wrong way | Only osTicket's own functions; a series that nobody has tested is refused | `tests/release_test.sh`, `tests/unit/run.php::the setup knows the same osTicket versions as the plugin` |
| Somebody who already controls the web application | The setup script runs osTicket's own code as administrator. Changed osTicket files would then run with full rights on the server | Links in the plugin's folder are refused; the rest is **not protected yet**: use the script only on a test server that you trust | No test |
| An administrator of osTicket | They change keys, addresses or switches | They may do that: **accepted** | No test |
