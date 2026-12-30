# servcheck

This is Cacti's Services monitoring plugin. It is based on, and replaces, the
Webseer plugin; if you still run Webseer, plan your migration to Servcheck.
This plugin allows you to add service monitoring to Cacti.
You simply add service check, allow service specific test
(like certificate check, long duration check, ...)
and you can add the expected response. Servcheck periodically run test
and notify if a service check fails. The plugin records statistics
about the connection and service response. Servcheck can send email notification
or run script when the status changes.

This plugin, like many others, integrates with Cacti's Maintenance or 'maint'
plugin so you can setup maintenance schedules so that known times when a service
is going to be down can be configured so that escallation does not needlessly
take place during maintenance periods.

## Versions and compatibility

This README describes the `main` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_servcheck/blob/main/INFO) | 1.0.3 | 1.2.29 |
| [Published v1.0.2](https://github.com/Cacti/plugin_servcheck/releases/tag/v1.0.2) | 1.0.2 | 1.2.29 |
| [Published v1.0.1](https://github.com/Cacti/plugin_servcheck/releases/tag/v1.0.1) | 1.0.1 | 1.2.29 |
| [Published v1.0](https://github.com/Cacti/plugin_servcheck/releases/tag/v1.0) | 1.0 | 1.2.29 |
| [Published v0.3](https://github.com/Cacti/plugin_servcheck/releases/tag/v0.3) | 0.3 | 1.2.24 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/servcheck`**, using the directory
name `servcheck` rather than `plugin_servcheck`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_servcheck/blob/main/CHANGELOG.md) for the version history.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Upgrading

`poller_servcheck.php` runs as a long-lived background process, so a running
copy keeps the old code in memory across a plugin upgrade. After upgrading the
plugin files, restart the servcheck background process (stop the running
`poller_servcheck.php`; Cacti's poller relaunches it on the next cycle) so it
picks up the new code. On upgrade the plugin also prunes its own bundled
development-only files (for example the `tests/` directory) from the installed
tree.


## Tests and results
Servcheck try to run test once or more than once (you can configure it).
If successful on the first attempt, no further tests will be performed.
Main result is ok/error. A lot of information are returned with main result.
After the test is completed, statistics are generated.
Based on the statistics, email notifications can be sent:
- service state change
- search text in result change
- certificate expiration
- long duration of test

Retuned data are stored too.

Each tests return specific data:
HTTP and HTTPS - returns webpage
SMTP, SMTPS - connect to SMTP server and displays banner and EHLO/HELO or authentication result
POP3, POP3S - try to server connection and eventually login and display first unread message
IMAP, IMAPS - try to server connection and eventually  login and display unread messages in inbox
DNS, DOH - try to resolve A (and AAAA for plaintext dns) record and return answer
LDAP and LDAPS - do searching in LDAP
FTP, SFTP - try to login and return directory listing
TFTP - try to download specific file
SCP - try to login and download specific file
SMB, SMBS - try to login and download specific file
MQTT - try to subscribe topic or wait for any message and print result
SNMP - get or walk specified OID and return answer
SSH_COMMAND runs a remote command. SSH_SFTP lists a remote directory. Both use the phpseclib 3 or 4 installation supplied by Cacti.
REST API (Basic, API key, OAuth2/Bearer token and Cookie based authentication) - send the request with the selected
authentication and return the response

An HTTP status of 400 or higher is an error for HTTP, HTTPS, REST API and DOH tests. For a page that must answer 401,
use an HTTP or HTTPS test with **Requires Authentication** checked; every other error status is still an error there.
A REST API or DOH response that contains the maintenance search string is not an error, whatever its status. The same
applies to an HTTP or HTTPS test with **Requires Authentication**.

A REST API test follows a redirect only on the same server (same scheme, host and port, or from http to https on the
same host). A redirect to another server is reported as an error, because the credential must not be sent there. Enter
the final address as the data URL.

At most 10 MB of a reply are read by the tests that use cURL, and the first 64 KB are stored. When a search string is
not found in a longer reply, the result and the log say so.

For all tests, the maintenance search string is looked for when the search string is empty or not found.

Tests are managed under **Management > Service Checker**. The tabs on that page list the tests, CA certificates,
proxies, credentials and Curl return codes. Grant the **Service Check Admin** realm to users who need to manage them.

## Dashboard
The **Dashboard** tab under **Management > Service Checker** shows every service check, or the checks of the
selected Cacti Sites, as cards built on the shared Cacti Card API. A check belongs to a Site through the Cacti device
whose hostname matches the check's hostname (ignoring a port or IPv6 brackets) or IP address; checks that match no
device with an existing Site are listed under **No Site** (a device without a Site, or whose Site was deleted, counts
as No Site). The **Site** filter takes several Sites (and **No Site**) at once. Its first option, **All Sites**, is
exclusive: picking it clears the Sites, picking a Site clears it, and an empty selection falls back to it. Where Cacti
ships select2 the filter is Cacti's own "N Selected" multi-select; older Cacti releases get jquery.multiselect.

- Cards marked **now** show the current state: Service Health, the Status Grid (one tile per check, linked to its
  log history), Results by Protocol, Protocol Mix, Alert Coverage (enabled checks that would notify someone),
  Certificate Expiry and, with more than one data collector, Checks by Data Collector.
- The other cards read the check log over the selected **Timespan**, which is Cacti's graph timespan: a preset such
  as Last Day, or a custom **From**/**To** range. They show Availability against the 99% and 99.9% marks, Failed
  Runs compared with the previous timespan, Response Time by Protocol, the Slowest Checks, the checks Closest to
  their Duration Trigger, and the Top Offenders. The log only reaches back as far as **How long to keep logs**
  allows (90 days by default; Never keeps every entry); the cards say so when the
  timespan goes further, and compare with the previous timespan only while the log still holds it.

Cards can be reordered, removed, re-added, expanded, opened in a dialog and refreshed. The layout, the Sites and the
auto-refresh interval are remembered per user. On Cacti releases that do not ship the Card API files, the plugin
loads its bundled copies (`js/cards.js`, `css/cards.css` and `css/card-widgets.css`).

## Intropage integration
When the Intropage plugin is installed, every Dashboard card is registered as an Intropage panel with the panel id
`servcheck_fleet_<card>` (for example `servcheck_fleet_health` or `servcheck_fleet_grid`). The panels register when
servcheck is installed, re-sync on each poller run (a cheap no-op while nothing changed) and unregister when servcheck
is uninstalled; nothing happens while Intropage is absent.

- The panels are user panels (refreshed by the poller every 5 minutes for each user who has them). A panel shows its
  data only to a user who holds the **Service Check Admin** realm, directly or through a user group; anyone else
  granted the panel in Intropage sees a short "no permission" notice. Panels registered by an earlier release as
  system panels are re-registered as user panels on the next poller run. Each user who placed one on a dashboard
  keeps the placement, now on a result row of their own that the next poller run fills, and the shared result is
  removed; a move that fails partway is finished on the next poller run. A panel an administrator disabled in
  Intropage stays disabled when servcheck re-registers it.
- Every panel takes one of Intropage's three columns (`quarter-panel`), except the Status Grid, which takes two
  (`half-panel`). Every panel registers with the normal height; grow it with Intropage's height control.
- Panel content fits the panel's rows the way Intropage's own panels do: the user's **Number of lines** setting
  (5 by default), doubled or tripled for a double or triple height panel. Each table, list or bar row takes a row,
  a row of summary tiles takes one (two tiles a row, four in the Status Grid), and a chart or gauge takes three.
  Charts and notes go first when space is short, and a cut list ends with a muted **+N more** link to the Dashboard.
  The Dashboard itself still shows every card in full.
- A panel shows the card's body without the card toolbar, and its alarm follows the card's header state (error red,
  warning yellow, OK green, otherwise grey). The log-based cards cover the last day. Intropage loads only the shared
  Card API stylesheet, so a panel that uses the plugin's own classes starts with one link to `css/dashboard.css`
  (versioned with the plugin version), whose rules are all scoped to `servcheck` classes and ids.
- A card still too large for its panel data shows a short summary and a link to the Dashboard.
- Closest to Duration Trigger and Checks by Data Collector show a "Not in use" notice when no check in the scope
  needs them.
- Each panel declares a `site` request variable (type `numeric_list` when the installed Intropage supports it,
  otherwise `string`; default `-1`). Upgrading Intropage changes the definitions, so the next poller run re-registers
  them with the new type. `-1` or empty means all Sites, `0` means No Site, a positive value is a Cacti site id, and
  values combine as a comma separated list (for example `3,7,0`) or an array of ids passed as
  `$panel['vars']['site']`.

## Graph template
You can create graph for each test. How to and template is in templates directory. 

## Important
Servcheck has great debug output. If you have any problem, try to run your test:
/path/to/php servcheck_process.php --id=<ID> --force --debug

To split the tests across several processes, run:
/path/to/php servcheck_process.php --process=N
Each process then runs its share of the tests (total number of tests divided by the maximum number of processes).

Example_script.sh shows you how to use returned variables in own script.

Test duration - default test duration is 3 seconds, you can change it in settings. If you need different for
specific test, change "Long duration alert" parameter in test. After that the max. duration will be
Long duration alert + 2 seconds.

Recommendation for tests with download -  please download only small not binary files.

Default Libcurl build doesn't compile all services. You have to compile again for SMB, LDAP, ...

For POP3 and IMAP tests is better insert correct username and password. Without credentials, the test only
shows that the server accepts connections. A mail test fails when the server refuses the connection, STARTTLS,
the login or, for POP3 and IMAP, access to the mailbox; the error holds the server's reply.

SCP is in insecure mode - doesn't check SSH server key!

MQTT is only plaintext. You can specify username and password. MQTT test waits for the first message from a given topic
or for any message if the topic has not been specified.

For SFTP, SCP or remote command you can use SSH key.

SSH and SFTP tests check the server host key before sending a credential. The
first check records the key's SHA256 fingerprint in the test's **SSH Host Key
Fingerprint** field, and later checks fail without logging in if the server
presents a different key. After a planned host key change, clear the field or
enter the new fingerprint (`ssh-keygen -lf` prints it). SCP tests enforce a
fingerprint entered in that field; they need cURL 7.80 or later to do so.
A remote data collector records the fingerprint in the main data collector's
database, and does not log in to a new SSH server while that database is
unreachable.

Credentials are encrypted in the database with AES-256-GCM under a random key.
Upgrading to 1.0 re-encrypts credentials saved by earlier releases; any it cannot
read are logged and must be entered again on the Credentials page.

Do not test other servers without permission!

Servcheck uses a file of certificates from common root CAs to check certificates. This will work
for certificates issued by common CAs. If you are using a custom CA
(for example, in a Microsoft AD environment), the test for that certificate will fail
because servcheck does not know your CA. You must upload the entire chain
(CA certificate and intermediate certificates). You then associate these with the test
where the certificate issued by your CA. **Check Certificate** is on by default for new
TLS tests; turn it off only for servers with self-signed certificates. A plain HTTP test
that is redirected to HTTPS always validates the HTTPS server's certificate.


## Installation

To install the servcheck plugin, simply copy the plugin_servcheck directory to
Cacti's plugins directory and rename it to simply 'servcheck'. Once you have done
this, goto Cacti's Plugin Management page, Install and Enable the servcheck. Once
this is complete, you can grant users permission to create service checks for
various services.

Go to Management -> Service Checker

For some tests you need install libcurl library. For more information about Curl/libcurl 
visit https://www.php.net/manual/en/book.curl.php


## Bugs and Feature Enhancements

Bug and feature enhancements for the servcheck plugin are handled in GitHub. If
you find a first search the Cacti forums for a solution before creating an issue
in GitHub - https://github.com/Cacti/plugin_servcheck

You can find more information on our forum - http://forums.cacti.net/viewtopic.php?t=62934

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

