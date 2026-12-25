# Deploy and Host tirreno on Railway

[![Deploy on Railway](https://railway.com/button.svg)](https://railway.com/deploy/tirreno?referralCode=sLjDXb&utm_medium=integration&utm_source=button&utm_campaign=tirreno)

[tirreno](https://github.com/tirrenotechnologies/tirreno) is an open-source security analytics app that watches what happens inside your product. Your backend sends it events such as sign-ins, page views and password changes, and tirreno gives every user a risk score, shows who looks like a stolen account, a bot or a fraudster, and keeps the timeline for you to review. This template runs the official image, pinned to v1.0.0-alpha, with Postgres.

## About Hosting tirreno

- **The first account is yours.** tirreno's sign-up page is open to whoever finds it first. Here your account is created before the site opens, and sign-up is closed.
- **Rules that score from the first event.** tirreno starts with every rule switched off. This template turns on the account takeover set; `RULES_PRESET` picks another one.
- **Scheduled jobs included.** Scores are worked out every 5 minutes by the same service, and work cut off by a restart is picked up again.
- **Sign-in protection.** After ten wrong passwords an address waits ten minutes. The installer is removed from the image.
- **Your data stays with you.** Nothing is sent to tirreno's online services unless you add a paid enrichment key yourself.
- **A clear page instead of a crash loop.** If a variable is wrong, or Postgres doesn't answer, the domain says what to fix.

## Common Use Cases

- Spotting account takeovers: failed sign-ins, new devices, password changes from an unusual place
- Finding bots, scrapers and requests to vulnerable addresses in your own app
- Reviewing or blocking suspicious users before an order, payout or promo code goes through
- An audit trail of user activity for internal tools

## Dependencies for tirreno Hosting

- Postgres (included)

### Deployment Dependencies

- [tirreno on GitHub](https://github.com/tirrenotechnologies/tirreno)
- [tirreno's documentation](https://docs.tirreno.com/)
- [Template source on GitHub](https://github.com/two-workspaces/tirreno)

### Implementation Details

**Sign in.** Set `ADMIN_EMAIL` to your address when you deploy. Then open the tirreno service's domain and sign in with it and with `ADMIN_PASSWORD` from the **Variables** tab. Password reset by email doesn't work, because the image can't send email: give `ADMIN_PASSWORD` a new value instead.

**Send events.** Copy the Tracking ID from tirreno's **API** page and send a form post from your backend, never from the browser:

```
curl https://YOUR-DOMAIN/sensor/ \
  -H "Api-Key: TRACKING-ID" \
  --data-urlencode "userName=user-42" \
  --data-urlencode "ipAddress=203.0.113.9" \
  --data-urlencode "url=/login" \
  --data-urlencode "userAgent=Mozilla/5.0 ..." \
  --data-urlencode "eventType=account_login" \
  --data-urlencode "eventTime=2026-01-31 12:00:00.000"
```

`eventTime` is in UTC. There are [libraries for PHP, Python, Node.js and WordPress](https://github.com/tirrenotechnologies). An app in the same Railway project can use `http://tirreno.railway.internal:8080/sensor/`. A wrong key also gets an empty answer with status 200; nothing is stored, and the refusal is in the deploy logs.

**Scores.** 99 is the most trusted and 0 the least. A new user has a score after the next run of the jobs; `CRON_MINUTES` sets how often they run. Weights, and what happens to users with a low score, are on the **Rules** page. Your own rules go into `rules/custom` on the volume.

**What is sent out.** By default, nothing. Country, VPN, Tor and data centre checks need tirreno's paid enrichment service: if you enter its key on the API page, the kinds of data you tick there (IP addresses, and emails, phone numbers and domains if you collect them) go to api.tirreno.com. Without a key the rules based on them don't fire. The update check on the Settings page asks the same server, only when you press it. The console's pages load a font from Google in your browser.

**Custom domain.** Add it to the tirreno service, then put it in `SITE`.

**Storage.** tirreno's authors count about 3 GB in Postgres per million events. On the **Settings** page you can have old events deleted.

**Memory.** Measured on Railway: at rest tirreno and Postgres use less than 0.1 GB each. With a 0.5 GB limit on both, 20 senders and 10 console readers at once were served without an error or a restart, at about 11 events a second, and neither service went above 0.17 GB. With 1 GB it was about 17 a second. Events that arrive faster wait for each other, so send them from a background job if your pages must not wait. To be faster, Postgres confirms an event just before it is on the disk: a crash can lose the last moment, a redeploy doesn't.

**Backups.** Turn on [volume backups](https://docs.railway.com/volumes/backups) for Postgres, which holds the events and accounts, and keep a copy of `PEPPER`: without it no password works.

## Why Deploy tirreno on Railway?

Railway gives tirreno an HTTPS address, keeps Postgres on a private network next to your app, and redeploys without losing events. There is no per-user price: you pay for the memory and storage the two services use.

This is an independent community template, not affiliated with or endorsed by tirreno technologies sàrl; tirreno is their registered trademark. The wrapper is MIT licensed. tirreno is licensed under the AGPL 3.0, and its source, with the few lines this template changes, is in the links above. v1.0.0-alpha is the current release, and its authors call it an alpha.
