# Fact-Check Agent PHP App

A PHP web app that uploads a PDF, extracts factual claims, searches live web evidence, and reports whether each claim is verified, inaccurate, or unsupported.

## Requirements

- PHP 8.1 or newer
- Composer
- PHP extensions: `dom`, `fileinfo`, `openssl`

## Install

```bash
composer install
```

## Run locally

```bash
php -S localhost:8000
```

Then open `http://localhost:8000`.

## Deploy

Upload the project to any PHP host or deploy through Render/Railway/Fly with Composer enabled. The public web root should point to this folder so `index.php` is served.

## How It Works

- `smalot/pdfparser` extracts selectable PDF text.
- Regex rules find claims containing dates, percentages, money, stats, or technical figures.
- DuckDuckGo live search returns evidence snippets.
- A scoring heuristic compares trusted domains, keyword overlap, and numeric/date matches.
- The result table can be downloaded as CSV.
