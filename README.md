# Hetzner Cloud WHMCS Module

**1.0 Final** · [راهنمای فارسی](README.fa.md) · [Download ZIP](https://github.com/parssafe/whmcs-hetzner-cloud/archive/refs/heads/main.zip) · [Provider API](https://docs.hetzner.cloud/reference/cloud)

Provision Hetzner Cloud servers from WHMCS and manage them from the client area. Import server types and locations, filter images by CPU architecture, and offer traffic charts, firewall rules and a browser console in English and Persian.

**ماژول هتزنر کلود برای فروش و مدیریت سرور ابری در WHMCS** | [نصب، تنظیمات و تصاویر پنل فارسی](README.fa.md)

![Hetzner Cloud WHMCS client area with resource cards and traffic chart](docs/screenshots/traffic.png)

## What you can do

- Import the provider’s server type names, check availability by location and review the EUR conversion rate and markup before applying product prices.
- Offer only compatible x86 or Arm images at checkout. Use a shared OS policy to limit the images customers can choose when ordering or rebuilding.
- Manage the service’s dedicated firewall, reverse DNS and Primary IPv4. Replacing a Primary IPv4 is different from adding a Floating IP. Review provider charges and plan for interruption.
- Inspect CPU usage when metrics are available and track outbound traffic against the included allowance. Open the browser console or reset the generated root password.

**Provider limits:** Traffic cutoff is checked periodically by WHMCS automation. It is not a real-time provider spending cap. Memory and disk capacity are not estimates of memory use or filesystem occupancy.

## Install and configure

The distribution includes a WHMCS provisioning module, admin addon and automation hook. It does not require either of the other provider modules. Local tests used PHP 8.2 and 8.3 with cURL, OpenSSL and mbstring. Use HTTPS and a working WHMCS cron.

1. Back up your files and database. [Download the repository ZIP](https://github.com/parssafe/whmcs-hetzner-cloud/archive/refs/heads/main.zip) and extract it outside your web root.
2. From the extracted directory, merge only `modules/` and `includes/` into the WHMCS root. Keep existing files for other modules. Check the path names and case below.
3. In **Addon Modules**, activate **Hetzner Cloud** and grant access to the required admin roles. Open the addon and select **Accounts**.
4. Create a project-scoped API token in Hetzner Cloud and add it as an account. Provisioning and server actions require write access. Verify the intended project before importing servers.
5. In **Products**, import the catalog or map a test product. Review currency, markup, billing cycles, allowed images, locations and availability before publishing it.
6. Test one isolated order on staging. Verify that the WHMCS service maps to exactly one VM, check access from the correct client account, and review the operation report before enabling automation. Provider actions can incur charges.

| Component | Path in WHMCS |
| --- | --- |
| Admin addon | `modules/addons/hetznercloud/` |
| Provisioning module | `modules/servers/HetznerCloud/` |
| Automation hook | `includes/hooks/HetznerCloud.php` |

## Panel screenshots

The screenshots use simulated data in the actual module UI. Available actions depend on the plan, account and administrator settings.

### Accounts, products and linked services

![Hetzner Cloud WHMCS admin addon: Accounts, products and linked services](docs/screenshots/admin.png)

### Reinstall an operating system

Select a family and version. **A reinstall erases the existing disk.** Confirm the target VM and back up its data first.

![Hetzner Cloud OS image selection in the Persian WHMCS client area](docs/screenshots/reinstall.png)

## Frequently asked questions

### Why is an image missing on one server type?

Compare the server type architecture with the image architecture and the allowed OS list. Refresh the catalog and synchronize the shared options. Do not force an x86-only image onto an Arm plan.

### Does a paid WHMCS invoice settle the provider bill?

No. WHMCS manages customer invoices and service dates. Provider billing is separate. Monitor provider credit and invoices independently. Check the WHMCS automation log and the provider state if a service remains suspended after payment.

### How should I report a problem?

Include the module version, PHP and WHMCS versions, steps to reproduce and a sanitized error code. Never post API keys, passwords, IP addresses, customer identifiers, private admin paths, console links or full logs. Report private issues through [Pars Safe](https://parssafe.com/).

Designed by **Mahdi Sedighi** · [Pars Safe](https://parssafe.com/). Keep third-party licenses and attribution notices with the bundled assets.
