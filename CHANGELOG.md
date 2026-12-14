# Changelog

All notable changes to this project are documented in this file.

## [Unreleased]

### Added

- PHP 8.6 GitHub Actions workflow and README status badge.

## [1.2.0] - 2026-11-04

### Added

- Mutable `sandbox` property for single and batch sending: `0`/`false` keeps original recipients, `1`/`true` selects simulated delivery, `2` selects failure, and `3` selects delivery with a reply.
- Immediate sandbox assignment validation that preserves the previous mode on invalid input, while retaining original recipient validation and normal API responses and errors.

## [1.1.0] - 2026-07-28

### Added

- Static `PureSms::formatNumber()` phone-number formatter, with `toE164()` as an equivalent alias, UK defaults, and an optional country calling code.
- Dependency-free direct-inclusion installation guidance.
- Individual PHP 8.1 through 8.5 GitHub Actions workflows and README status badges.

## [1.0.0] - 2026-07-21

### Added

- Initial single-class PHP client for PureSMS single and batch SMS sending.
- Scheduled message and batch cancellation.
- Constant-time PureSMS webhook signature verification.
- Composer metadata, PHPUnit coverage, documentation, and GitHub Actions CI.
