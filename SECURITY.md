# Security policy

## Supported versions

Security fixes are applied to the latest released version on `master`.

## Reporting a vulnerability

Please use GitHub’s private security-advisory reporting flow for this repository. Do not include PureSMS API keys, webhook secrets, phone numbers, or message content in a public issue.

Reports should include a clear reproduction, affected version, impact, and any proposed mitigation. Maintainers will acknowledge receipt and coordinate a fix and disclosure timeline through the private report.

## Sandbox data handling

The SDK's `sandbox` property replaces outgoing recipients with provider simulator numbers. API credentials, sender, message content, and options are still sent to the configured API endpoint and require the same protection as normal requests. Disabling sandbox restores original recipients on subsequent sends; cancellation methods always act on the supplied message or batch IDs.
