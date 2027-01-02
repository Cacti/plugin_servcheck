# ChangeLog

--- develop ---

* issue#195: Report REST API and DNS over HTTPS checks as an error when the server answers with an HTTP status of 400 or higher, not only 404, and HTTP and HTTPS checks with Requires Authentication when the status is an error other than 401, also if the search string is found. After the upgrade, a check whose server answers with such a status changes from Up to Down. For these checks, a response with the maintenance search string stays Up. For a page that is expected to answer 401, use an HTTP or HTTPS check with Requires Authentication
* issue#195: Look for the maintenance search string also when a search string is set and not found, as the form says, instead of sending a search alert
* issue#195: Show the number of an HTTP status without a description, for example `429` or `520`, in the notification mail instead of an empty HTTP Code and a PHP warning in the log
* issue#195: Save the result and the state of a check before the notification mail is sent and the Status Change Command is started, and do neither when the state cannot be saved. A reply larger than the database accepts made both repeat on each run, or no mail was sent when the Trigger was above one. Store at most 64 KB of a reply, and stop the download of a cURL check at 10 MB; a search string after that point is not found, which the result and the log then say. A process that ends between saving and mailing loses that mail and command
* issue#195: Follow the redirects of a REST API check only on the same server (same scheme, host and port, or from http to https on the same host), so that a key, login or cookie is not sent to another server. After the upgrade, a check whose data URL redirects to another server changes from Up to Down and names that server; enter the final address as the data URL
* issue#195: Send a DNS over HTTPS query to `/resolve` or `/dns-query` instead of a path with two slashes, which some servers refuse
* issue#195: Use the stored OAuth2 token of a REST API check until it expires instead of logging in for each run, and log in again when the server no longer accepts it
* issue#195: Report a mail check as an error when the server refuses the connection, STARTTLS, the login or the mailbox, and show the reply of the server, instead of accepting any answer. After the upgrade, a check with a wrong user or password, or whose server answers for example `421` or `554`, changes from Up to Down
* issue#195: Report a mail check as an error when the server closes the connection in the middle of a reply
* issue#195: Complete the IMAP login on servers that offer `AUTH=PLAIN` or `AUTH=LOGIN`, use the `LOGIN` command where neither is offered, and use `AUTH PLAIN` on SMTP servers that do not offer `LOGIN`
* issue#195: Start TLS on POP3 servers with the `STLS` command, so POP3 STARTTLS checks work
* issue#191: Keep the Intropage, dashboard and transport tests independent of Pest execution order
* issue#193: Store the certificate expiry date and the date of the last expiry notification correctly when Cacti's date display format is not `Y-m-d`, so the expiry mail is sent once for each interval instead of on every poller run, and the log history and dashboard show the expiry date
* issue#193: Send a certificate expiry mail only when the check has read a certificate, read the certificate of REST API checks over HTTPS, and keep the certificate expiration option only for test types that use TLS
* issue#193: Count only slow runs in a row for the long duration alert; a run with a normal duration now resets the count
* issue#198: Show the stored Check Certificate, Enable test, Enable run script and Email notification values when editing a service test on Cacti 1.2.x, instead of turning them back on, and turn Check Certificate on when a test changes from a type without TLS to one that uses it

--- 1.0.3 ---

* security#183: Encode the username and password placed in FTP, SCP and MQTT addresses, so characters such as `/ ? # % :` reach the server unchanged. A value that was stored already encoded as a workaround (for example `%2F` for `/`) must be saved again with the real character
* issue#181: Show one Notify Accounts picker when editing a service test
* issue#184: Send an SMB username that holds `@`, and a proxy login that holds a percent sign, to the server unchanged. A proxy user or password that was stored already encoded as a workaround (for example `%25` for `%`) must be saved again with the real character

--- 1.0.2 ---

* feature#176: Open the Tests list from each Service Health and Certificate Expiry dashboard tile, filtered to exactly the checks the tile counts in the dashboard's Site scope; the Tests list gains the dashboard states in its State filter and new Certificate and Site filters
* issue#177: Stop logging a PHP notice ("fwrite(): Send of N bytes failed with errno=32 Broken pipe") on every poll when a mail server drops the connection; the socket write failure is now reported only as the test's error

--- 1.0.1 ---

* security#173: Show the Intropage panels only to users who hold the Service Check Admin realm: register them as user panels, render a short notice for anyone else granted the panel, remove the shared result left by the earlier system panels, and keep a panel disabled in Intropage disabled on re-registration
* feature#171: Share the Service Check dashboard cards with Intropage: register them as Intropage panels (per user, checked against the plugin's Service Check Admin realm since #173) as `servcheck_fleet_<card>` on install, re-sync the registrations on each poller run and withdraw them on uninstall; panels show the card body with an alarm from the card state, fall back to a summary when too large, and accept a `site` variable (`-1` all, `0` No Site, comma separated site ids). Make the Dashboard Site filter a multi-select that takes several Sites and No Site at once
* feature#172: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 1.0 ---

* feature: enhance the certificate expiry notification to daily once the certificate expires within 5 days. The days_left > 5 threshold changes behaviour: notifications now go out daily for the last 5 days, not only after expiry
* security#GHSA-4wq9-cmxp-93rp: Sanitize the CA, proxy and credential list filters and bind them as prepared-statement parameters, grouping the proxy filter's name and hostname match
* security#GHSA-gw3w-vc47-r4wj: Require a CSRF-checked POST for the Tests list enable and disable actions and the Log History purge action
* security: Add a version-safe CSP nonce (`plugin_servcheck_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Bind the Tests list filter as prepared-statement parameters and group its conditions so the State filter applies
* security: Encrypt credentials with AES-256-GCM under a random 32-byte key instead of AES-256-CBC under a key with about 43,200 possible values, and re-encrypt existing credentials on upgrade
* security: Escape test names, results, errors and cURL responses on the Log History, Tests, CA, proxy and credential pages, in edit page headers, bulk action confirmations and notification emails, so text returned by a monitored server cannot run script in a Cacti session or a mail client
* security: Negotiate only TLS 1.2/1.3 for SMTP/IMAP/POP3 STARTTLS and implicit-TLS mail checks instead of `STREAM_CRYPTO_METHOD_TLS_CLIENT`, which also enables the weak TLS 1.0/1.1 protocols
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class and move the filter rows selects' inline `onChange` handlers into the ready block (bound via change, not click) so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* security: Require a CSRF-checked POST for saves and bulk actions on the Tests, Credentials, CA and Proxy pages
* security: Stop resending HTTP Basic credentials to another host after a redirect when a web test uses a proxy
* security: Turn Check Certificate on by default for new TLS tests, verify the certificate of an HTTPS server that a plain HTTP test is redirected to, verify SSH and SFTP host keys against a per-test fingerprint recorded on first use, and enforce a fingerprint set for SCP tests
* issue#146: Clean up multiline backslash escapes, unclosed `<i>` tag, typos, and singular/plural forms in `includes/arrays.php`, `servcheck_credential.php`, `servcheck_test.php`, `servcheck_ca.php`, and `servcheck_proxy.php`, give the plugin-owned strings in those files the `servcheck` text domain, fix the Clear statistics and Clear log button titles that read 'Duplicate item', regenerate `locales/po/cacti.pot` to include the certificate-expiry interval strings from `setup.php`, and move the repeated bulk action confirmation markup in `servcheck_test.php`, `servcheck_credential.php`, `servcheck_ca.php`, and `servcheck_proxy.php` into `servcheck_render_action_confirm()` with no behavior change, to keep new-code duplication under the project's quality gate
* issue#160: Send the Tests list enable/disable and Log History purge actions as a CSRF-checked POST through `csrf_check()`, which every supported Cacti release provides, instead of the develop-only `csrf_guard()` that failed with a fatal error on Cacti 1.2.x
* issue#161: Keep logs for the How long to keep logs period, or indefinitely with Never, instead of deleting every log entry older than 30 days on each poll; default the setting to 90 days and treat an unlisted stored value as 90 days
* issue: Add unit coverage for the shared network helpers and allowlist the network service-check includes in the patch-coverage gate, since they require live servers to exercise
* issue: Batch permission changes in plugin CI and fail the log check when the Cacti log is missing or unreadable. Remove unsupported Composer quality steps from the Cacti 1.2.x fixture.
* issue: Better plaintext DNS - return all A and AAAA records
* issue: Better themes support
* issue: Bring the plugin to PHPStan level 8 with native return/parameter type declarations and fix the bugs it uncovered (duplicate credential-load block and undefined variables in the MQTT test, a credential lookup checking the wrong variable in the cURL/SSH/REST tests, an SSH private-key cleanup that never ran, a wrong variable in the poller warning, missing globals, dead bulk-action confirmation variables on the credential page, a mistyped credential key and duplicate form-field keys, and several unguarded database-row and certificate accesses)
* issue: De-duplicate the service-check runners by extracting shared helpers (`servcheck_load_credential()`, `servcheck_evaluate_search()`, and mail connect/TLS/certificate helpers) so credential handling, search-string evaluation and the mail handshake live in one place
* issue: Detect whether Cacti provides phpseclib 3 or 4 and call the matching SSH, SFTP and key loader API, preferring phpseclib 3 when both are installed
* issue: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* issue: Ensure lib/poller.php is loaded wherever its functions (exec_background, replicate_out_table, unregister_process) are used rather than relying on it being included elsewhere
* issue: Fix a fatal "Call to undefined function replicate_out()" by only re-registering hooks during an actual version upgrade and loading core lib/poller.php robustly before doing so
* issue: Fix tests timeouts, improved error detection
* issue: Keep the status-legend chips equal width (sized to the longest label, laid out as a CSS grid so chips stay equal across wrapped rows) as the legend wraps responsively
* issue: Measure CI coverage with xdebug instead of pcov so the plugin's own sources are instrumented (pcov auto-scopes to the Composer root and skipped cacti/plugins/, leaving the patch-coverage gate with nothing to measure)
* issue: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* issue: Refresh the README's release and source compatibility, installation guidance and source-checked behavior
* issue: Replace constructs deprecated in PHP 8.5 (the no-op `curl_close()` calls in the service check tests); the replacements also run on PHP 8.2
* issue: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* feature: Add a configurable User-Agent setting for HTTP/HTTPS and other cURL based service checks, so outdated-browser blocking no longer rejects the plugin's requests
* feature: Add a Service Check Dashboard tab built on the shared Cacti Card API, with a Site filter, Cacti's graph timespan (a preset or a custom From/To range) and a per-user auto-refresh interval. Live cards show service health, a status grid linked to each check's log history, results and mix by protocol, alert coverage, certificate expiry and checks per data collector; timespan cards show availability, failed runs against the previous timespan, response time by protocol, the slowest checks, the checks closest to their duration trigger and the top offenders. Every card says what it measures and over which period. The Card API files (`js/cards.js`, `css/cards.css`, `css/card-widgets.css`) are bundled and loaded only when Cacti core does not ship them
* feature: Add a Status column to the Tests list (right after Name) that shows each service check's current state as a colour-coded pill, reusing the status legend's solid colours so the badge stays legible on top of the row tint on every theme
* feature: Add an option to set the interval of email notification instead of once daily, however, send the email notification everyday if the certificate expiry date is passed
* feature: Add configurable test timeout
* feature: Add cpu/memory statistics
* feature: Add log retention
* feature: Add readable, severity-highlighting stylesheets for every Cacti 1.2.x theme (classic, dark, midwinter, modern, paper-plane, paw, sunrise) and move them into a `css/` directory loaded via the `page_head` hook
* feature: Add return data size stats
* feature: Add Servcheck graph template
* feature: Better process control
* feature: Command run only for selected tests

--- 0.3 ---

! IMPORTANT - A lot of changes in 0.3. I tried to convert old data.
! The update will create a copy of the MySQL tables in case of errors or data loss.

* feature: Enhance the usage of custom certificate
* feature: Add certificate expiration notification, add this check to all tests with certificates
* feature: Add SFTP, SCP, SSH command test
* feature: Add SSH keys credential method
* feature: Add option to turn off email notifications for individual tests
* feature: Add attempts - try again if test failed
* feature: Better logging and graphs
* feature#9: Add Rest API
* feature#23: Add MQTT and DNS over HTTPS test
* feature: Add ability to bypass resolver for HTTP/HTTPS tests
* feature: Add long duration test notification
* issue: Better result logic and notification
* issue#35: Fix certificate check does not function as expected
* issue#2: Fix graph legend overlap
* issue#31: Fix poller_servcheck.php does not run any test when it runs automatically from cacti poller
* issue: Unable to save poller for service check
* issue#27: Fix all tests are enabled, however, some get performed and some don't
* issue#30: Fix DNS tests
* issue: Better input validation
* issue#42: Fix tests duplicating
* issue#48: Down trigger more than 1 email is not sent


--- 0.2 ---

* issue#17: Remove dependency on thold plugin, notify lists remain if thold is installed
* issue#15: Fix DNS test issue
* issue#19: Rename old thold names, fix incorrect variable
* issue: Fix incorrect result logic
* feature#14: add settings tab, add send email separately option

--- 0.1 ---

* Initial public release: Based on plugin webseer version 3.2

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.

