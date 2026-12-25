# Link Drift for Elementor

A WordPress migration can leave a working button pointing at the wrong store. A status check may still return HTTP 200. Link Drift compares the stored destination of each Elementor URL control with a pre-migration snapshot and identifies the control that changed.

## Release check

Install the repository ZIP as a plugin on both environments. Use PHP 7.4+ and WP-CLI. Run the first command on the source site before migration. Transfer the JSON file privately to the destination and run the second command from that WordPress installation.

```sh
wp link-drift snapshot > "$HOME/before.json"
wp link-drift check < "$HOME/before.json"
```

The second command takes a fresh snapshot in memory. It returns a nonzero exit status for findings or invalid input, so a deployment script can stop for review. Neither command updates content or requests the linked URLs.

### Example output

```text
stale-host    82/a42/button/link/url
missing       95/b15/image/link/url
changed       98/c21/icon-list/icon_list/2/link/url
```

Read each locator as **post ID / element ID / widget type / settings path**. For the first finding, open post 82 in Elementor and inspect button a42. The last example points at the third item in a repeater.

| Finding | What to check |
| --- | --- |
| stale-host | A current control still references the original site hostname, even on a newly added widget |
| missing | A saved URL disappeared or the widget ID or setting path changed |
| changed | The destination differs after allowing the expected site hostname replacement |

## Comparison rules

The snapshot includes published Elementor documents, including published templates. A control is a nonempty string under a settings key named `url`. This can include media files. Nested widgets are tracked by ID, so moving a button between containers on the same page preserves its identity.

The report stores hosts and SHA-256 digests of destination details. Raw paths and query values are omitted. Treat snapshots as private because IDs, hostnames and predictable destinations may still be identifiable.

For absolute URLs the check ignores scheme and port. Paths, query order and fragments matter. Only an exact source hostname is mapped to the destination hostname. Repeater reordering and changed post IDs may require manual review. Dynamic tags, inline HTML, redirects and rendered JavaScript are outside the scan. A passing result only covers the stored controls checked.

## Local tests

Run `php tests/run.php` without WordPress for fixture checks. Before using this as a deployment gate, clone a staging page, save a baseline, remove one button link, change another and verify both locators. Restore the links and rerun the check.
