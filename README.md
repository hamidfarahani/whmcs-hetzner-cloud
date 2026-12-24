# Hetzner Cloud module for WHMCS

Sell Hetzner Cloud servers from WHMCS with your own Hetzner API token. WHMCS talks directly to the Hetzner API: there is no middleman, license check or encoded file.

- Creates, suspends, unsuspends, rescales and terminates servers
- Loads server types, locations and images live from Hetzner
- Lets customers control power, reinstall the operating system, reset the root password, open the console and see traffic usage

Written for WHMCS 9.1 and PHP 8.1 or later, using the PHP version your WHMCS release supports. It needs the PHP `curl` extension.

## Install

1. Copy `modules/servers/hetznercloud` into the `modules/servers` directory of your WHMCS installation.
2. In the [Hetzner Console](https://console.hetzner.com/), open the project that will hold your customers' servers. Under **Security > API tokens**, create a token with **Read & Write** permission.
3. In WHMCS, go to **Configuration > System Settings > Servers** and add a server:
   - **Module**: Hetzner Cloud
   - **Hostname**: `api.hetzner.cloud`, for reference only
   - **Password**: the API token
4. Click **Test Connection**. This checks that the token works, but not that it has write permission.
5. Add the server to a server group.

Use a separate Hetzner project for WHMCS, so that the token cannot reach your other servers.

## Configure a product

Create a product of type **Other**. (**Server/VPS** also works, but its order form asks customers for a root password and nameservers, which this module does not use.) On the **Module Settings** tab, choose **Hetzner Cloud** and your server group, then set:

| Setting | Purpose |
| --- | --- |
| Server Type | Loaded from Hetzner, with the locations that offer it |
| Location | Loaded from Hetzner. Leave empty to let Hetzner choose |
| Image | Loaded from Hetzner, including your own snapshots |
| SSH Keys | Optional. Names or IDs of keys in the Hetzner project, separated by commas |
| User Data | Optional cloud-init data |
| Disable IPv4, Disable IPv6 | Create servers without that kind of address |
| Upgrade Disk | Enlarge the disk on Change Package. The server can then never be downgraded |

The last three appear in Advanced Mode. To provision on payment, select **Automatically setup the product as soon as the first payment is received**.

### Let customers choose

- **Server type, location or image**: add a Configurable Option named exactly `Server Type`, `Location` or `Image`. Name its choices `value|Label`, for example `fsn1|Falkenstein` or `ubuntu-24.04|Ubuntu 24.04`. The choice replaces the product setting.
- **SSH key**: add a product custom field named exactly `SSH Public Key` and show it on the order form.

Without an SSH key, Hetzner generates a root password, which is stored as the service password.

## What each command does

| WHMCS command | Effect at Hetzner |
| --- | --- |
| Create | Creates the server and stores its ID in the `Hetzner Server ID` custom field |
| Suspend | Cuts the power. Hetzner still bills for a server that is off |
| Unsuspend | Turns the server on |
| Terminate | **Permanently deletes** the server, its attached volumes and its primary IPv4 |
| Change Package | Shuts the server down, changes its type and turns it back on |

- Terminate can be run again if a volume or IP address could not be deleted the first time.
- Change Package waits for Hetzner to finish, which can take several minutes. If your web server stops the request first, run it again.
- Uploaded customer SSH keys stay in the Hetzner project, because several services can share one.

### Link an existing server

Add the label `whmcs-service=s<service ID>` to the server in the Hetzner Console, then enter its ID in the service's `Hetzner Server ID` field. The module refuses to touch a server without the matching label, so a wrong ID cannot affect another customer.

## Browser console

Hetzner provides the console as a VNC WebSocket address, which browsers cannot open directly. By default, customers see that address and its password, for use in a compatible VNC client.

To show the console inside the client area, download a [noVNC release](https://github.com/novnc/noVNC/releases) and copy its `core` and `vendor` directories to `modules/servers/hetznercloud/novnc/`.

## Automatic prices

Price sync sets the price of every recurring Hetzner Cloud product to the current cost of its server and IPv4 address plus a margin. It runs with the WHMCS daily cron and is off by default.

1. Copy `pricing.example.php` to `pricing.php` in the module directory. Set the margin, but leave `enabled` as `false`.
2. Preview the result. This changes nothing: `php scripts/price_sync.php /path/to/whmcs`
3. Set `enabled` to `true`, then open any Hetzner Cloud product in WHMCS and click **Save Changes**, so that WHMCS loads the module's hook.

- Your WHMCS currencies must include the one Hetzner bills you in. Prices are converted with the WHMCS exchange rates.
- Every enabled billing cycle is updated, without a discount for longer cycles. Disabled cycles stay disabled.
- If a price would move by more than `max_change` percent, the product keeps its prices and you get an email.
- If the Hetzner API cannot be reached, nothing changes and you get an email.
- When a type is sold out in the product's location, sales are paused with WHMCS stock control and resumed later. Products that already use stock control are left alone. Hetzner does not guarantee this information.
- Existing services keep their price. You get an email when one no longer covers its cost.
- Products that let customers choose the server type or location are skipped.

## Troubleshooting

Turn on **Configuration > System Logs > Module Log** to record every API request. The token, passwords, console addresses and user data are removed from the log. Customers see general messages; the details are in the log.

## Development

```bash
composer install
./scripts/test.sh
```

The tests replace the HTTP client with a fake and never contact Hetzner.

To test against the real API, use a token for an empty project. This creates a billed CAX11 server, waits until it is running, and deletes it:

```bash
RUN_LIVE=1 HCLOUD_TOKEN=your-token ./scripts/live_test.sh
```

Set `LIVE_SERVER_TYPE`, `LIVE_LOCATION` or `LIVE_IMAGE` to change what is created. The script refuses to run in CI.

## License

[MIT](LICENSE). This project is not affiliated with Hetzner or WHMCS.
