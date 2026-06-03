<?php
declare(strict_types=1);

$autoload = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

use Smalot\PdfParser\Parser;

const FACT_PATTERNS = [
    '/\b\d{4}\b/i',
    '/\b\d+(?:\.\d+)?\s?%/i',
    '/\$[\d,]+(?:\.\d+)?(?:\s?(?:million|billion|trillion|m|bn|b))?/i',
    '/\b\d+(?:\.\d+)?\s?(?:million|billion|trillion|m|bn|tb|gb|mw|gw|kg|km|users|customers|employees|countries|stores)\b/i',
    '/\b(?:Q[1-4]\s*)?\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4}\b/i',
    '/\b(?:january|february|march|april|may|june|july|august|september|october|november|december)\s+\d{1,2},?\s+\d{4}\b/i',
];

const TRUSTED_DOMAINS = [
    'who.int',
    'worldbank.org',
    'imf.org',
    'oecd.org',
    'data.gov',
    '.gov',
    '.edu',
    'sec.gov',
    'statista.com',
    'gartner.com',
    'mckinsey.com',
    'forrester.com',
    'pewresearch.org',
    'census.gov',
    'bls.gov',
    'reuters.com',
    'apnews.com',
];

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function clean_text(?string $text): string
{
    $text = $text ?? '';
    $text = str_replace(["\u{201C}", "\u{201D}", "\u{2019}"], ['"', '"', "'"], $text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    return trim($text);
}

function split_sentences(string $text): array
{
    $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"\'])/', $text) ?: [];
    return array_values(array_filter(array_map('clean_text', $parts), fn ($part) => strlen($part) > 20));
}

function find_fact_signals(string $sentence): array
{
    $signals = [];
    foreach (FACT_PATTERNS as $pattern) {
        preg_match_all($pattern, $sentence, $matches);
        foreach ($matches[0] as $match) {
            $signals[] = trim($match);
        }
    }

    $signals = array_values(array_unique($signals));
    usort($signals, fn ($a, $b) => stripos($sentence, $a) <=> stripos($sentence, $b));
    return $signals;
}

function extract_pdf_text(string $path): array
{
    if (!class_exists(Parser::class)) {
        throw new RuntimeException('PDF parser is not installed. Run composer install before using the app.');
    }

    $parser = new Parser();
    $pdf = $parser->parseFile($path);
    $pages = [];

    foreach ($pdf->getPages() as $index => $page) {
        $pages[] = [
            'page' => $index + 1,
            'text' => clean_text($page->getText()),
        ];
    }

    return $pages;
}

function extract_claims(array $pages, int $maxClaims): array
{
    $claims = [];
    $seen = [];

    foreach ($pages as $page) {
        foreach (split_sentences($page['text']) as $sentence) {
            $signals = find_fact_signals($sentence);
            if (!$signals) {
                continue;
            }

            $fingerprint = substr(preg_replace('/\W+/', '', strtolower($sentence)) ?? '', 0, 160);
            if (isset($seen[$fingerprint])) {
                continue;
            }

            $seen[$fingerprint] = true;
            $claims[] = [
                'page' => $page['page'],
                'claim' => $sentence,
                'signals' => implode(', ', array_slice($signals, 0, 8)),
            ];

            if (count($claims) >= $maxClaims) {
                return $claims;
            }
        }
    }

    return $claims;
}

function duckduckgo_search(string $query, int $limit = 4): array
{
    $url = 'https://duckduckgo.com/html/?q=' . rawurlencode($query);
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 15,
            'header' => "User-Agent: Mozilla/5.0 fact-check-agent/1.0\r\nAccept: text/html\r\n",
        ],
    ]);

    $html = @file_get_contents($url, false, $context);
    if ($html === false) {
        throw new RuntimeException('Live web search failed.');
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' result ')]") ?: [];
    $results = [];

    foreach ($nodes as $node) {
        $link = (new DOMXPath($node->ownerDocument))->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' result__a ')]", $node)->item(0);
        if (!$link instanceof DOMElement) {
            continue;
        }

        $snippet = (new DOMXPath($node->ownerDocument))->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' result__snippet ')]", $node)->item(0);
        $results[] = [
            'title' => clean_text($link->textContent),
            'url' => html_entity_decode($link->getAttribute('href'), ENT_QUOTES, 'UTF-8'),
            'snippet' => $snippet ? clean_text($snippet->textContent) : '',
        ];

        if (count($results) >= $limit) {
            break;
        }
    }

    return $results;
}

function normalize_number(string $value): ?float
{
    $cleaned = strtolower(str_replace([',', '$', '%'], '', trim($value)));
    $multiplier = 1.0;

    if (preg_match('/\b(?:trillion)\b/', $cleaned)) {
        $multiplier = 1000000000000;
    } elseif (preg_match('/\b(?:billion|bn|b)\b/', $cleaned)) {
        $multiplier = 1000000000;
    } elseif (preg_match('/\b(?:million|m)\b/', $cleaned)) {
        $multiplier = 1000000;
    }

    if (!preg_match('/\d+(?:\.\d+)?/', $cleaned, $match)) {
        return null;
    }

    return (float) $match[0] * $multiplier;
}

function numeric_values(string $text): array
{
    preg_match_all('/\$?[\d,]+(?:\.\d+)?\s?(?:%|million|billion|trillion|m|bn|b)?/i', $text, $matches);
    $values = [];

    foreach ($matches[0] as $match) {
        $value = normalize_number($match);
        if ($value !== null) {
            $values[] = $value;
        }
    }

    return $values;
}

function score_domain(string $url): int
{
    $url = strtolower($url);
    foreach (TRUSTED_DOMAINS as $domain) {
        if (str_contains($url, $domain)) {
            return 2;
        }
    }

    return 0;
}

function evidence_score(array $claim, array $evidence): array
{
    $claimNumbers = numeric_values($claim['claim']);
    $evidenceText = implode(' ', array_map(fn ($item) => $item['title'] . ' ' . $item['snippet'], $evidence));
    $evidenceNumbers = numeric_values($evidenceText);
    $domainPoints = array_sum(array_map(fn ($item) => score_domain($item['url']), $evidence));
    $tokens = preg_match_all('/[A-Za-z]{5,}/', strtolower($claim['claim']), $tokenMatches) ? $tokenMatches[0] : [];
    $textHits = 0;

    foreach ($tokens as $token) {
        if (str_contains(strtolower($evidenceText), $token)) {
            $textHits++;
        }
    }

    $exactNumberHits = 0;
    foreach ($claimNumbers as $claimValue) {
        foreach ($evidenceNumbers as $evidenceValue) {
            $tolerance = max(abs($claimValue) * 0.02, 1);
            if (abs($claimValue - $evidenceValue) <= $tolerance) {
                $exactNumberHits++;
                break;
            }
        }
    }

    $score = $domainPoints + min($textHits, 6) + ($exactNumberHits * 4);

    if (!$evidence) {
        return ['False / No evidence found', $score, 'No live-web evidence was returned for this claim.'];
    }
    if ($exactNumberHits > 0 && $score >= 7) {
        return ['Verified', $score, 'A matching figure/date appeared in the returned evidence.'];
    }
    if ($claimNumbers && $evidenceNumbers && $exactNumberHits === 0 && $score >= 5) {
        return ['Inaccurate / Needs review', $score, 'Related evidence was found, but the key figure did not match.'];
    }
    if ($score >= 6) {
        return ['Needs human review', $score, 'Related sources were found, but the automated check could not prove the claim.'];
    }

    return ['False / No evidence found', $score, 'Evidence was weak or unrelated.'];
}

function check_claim(array $claim): array
{
    try {
        $evidence = duckduckgo_search('"' . substr($claim['claim'], 0, 180) . '"');
        if (!$evidence) {
            $evidence = duckduckgo_search(substr($claim['claim'], 0, 220));
        }

        [$verdict, $score, $reason] = evidence_score($claim, $evidence);
        $evidenceLines = [];
        foreach ($evidence as $index => $item) {
            $evidenceLines[] = ($index + 1) . '. ' . $item['title'] . ' - ' . $item['url'] . "\n   " . $item['snippet'];
        }

        return [
            'page' => $claim['page'],
            'claim' => $claim['claim'],
            'signals' => $claim['signals'],
            'verdict' => $verdict,
            'confidence' => min($score * 10, 100),
            'reason' => $reason,
            'evidence' => implode("\n", $evidenceLines),
        ];
    } catch (Throwable $error) {
        return [
            'page' => $claim['page'],
            'claim' => $claim['claim'],
            'signals' => $claim['signals'],
            'verdict' => 'Search failed',
            'confidence' => 0,
            'reason' => $error->getMessage(),
            'evidence' => '',
        ];
    }
}

function csv_data_uri(array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, ['Page', 'Claim', 'Signals', 'Verdict', 'Confidence', 'Reason', 'Evidence']);

    foreach ($rows as $row) {
        fputcsv($handle, [$row['page'], $row['claim'], $row['signals'], $row['verdict'], $row['confidence'], $row['reason'], $row['evidence']]);
    }

    rewind($handle);
    $csv = stream_get_contents($handle) ?: '';
    fclose($handle);

    return 'data:text/csv;charset=utf-8;base64,' . base64_encode($csv);
}

$error = null;
$pages = [];
$claims = [];
$report = [];
$textPreview = '';
$maxClaims = max(3, min(30, (int) ($_POST['max_claims'] ?? 12)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!isset($_FILES['pdf']) || $_FILES['pdf']['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload a PDF file to begin.');
        }

        $type = mime_content_type($_FILES['pdf']['tmp_name']) ?: '';
        if (!str_contains($type, 'pdf') && !str_ends_with(strtolower($_FILES['pdf']['name']), '.pdf')) {
            throw new RuntimeException('Only PDF uploads are supported.');
        }

        $pages = extract_pdf_text($_FILES['pdf']['tmp_name']);
        $textPreview = trim(implode(' ', array_column($pages, 'text')));
        if ($textPreview === '') {
            throw new RuntimeException('No selectable text was found in this PDF.');
        }

        $claims = extract_claims($pages, $maxClaims);
        if (isset($_POST['verify']) && $claims) {
            foreach ($claims as $claim) {
                $report[] = check_claim($claim);
            }
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Fact-Check Agent</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <main class="shell">
        <section class="topbar">
            <div>
                <p class="eyebrow">Truth Layer</p>
                <h1>Fact-Check Agent</h1>
                <p class="subtitle">Upload a marketing PDF, extract claim-like statements, search live evidence, and flag risky facts.</p>
            </div>
            <div class="status-card">
                <span>PHP Web App</span>
                <strong><?= class_exists(Parser::class) ? 'Ready' : 'Needs composer install' ?></strong>
            </div>
        </section>

        <?php if ($error): ?>
            <div class="alert"><?= h($error) ?></div>
        <?php endif; ?>

        <form class="upload-panel" method="post" enctype="multipart/form-data">
            <label>
                <span>PDF document</span>
                <input type="file" name="pdf" accept="application/pdf" required>
            </label>
            <label>
                <span>Claims to verify</span>
                <input type="number" name="max_claims" min="3" max="30" value="<?= h((string) $maxClaims) ?>">
            </label>
            <div class="actions">
                <button name="extract" value="1" type="submit">Extract claims</button>
                <button name="verify" value="1" type="submit" class="primary">Verify claims</button>
            </div>
        </form>

        <?php if ($claims): ?>
            <section class="metrics">
                <div><span>Pages read</span><strong><?= count($pages) ?></strong></div>
                <div><span>Candidate claims</span><strong><?= count($claims) ?></strong></div>
                <div><span>Checked</span><strong><?= $report ? date('H:i') : 'Not yet' ?></strong></div>
            </section>
        <?php endif; ?>

        <?php if ($report): ?>
            <?php
                $verified = count(array_filter($report, fn ($row) => str_contains($row['verdict'], 'Verified')));
                $inaccurate = count(array_filter($report, fn ($row) => str_contains($row['verdict'], 'Inaccurate')));
                $false = count(array_filter($report, fn ($row) => str_contains($row['verdict'], 'False')));
            ?>
            <section class="summary">
                <div><span>Verified</span><strong><?= $verified ?></strong></div>
                <div><span>Inaccurate / review</span><strong><?= $inaccurate ?></strong></div>
                <div><span>False / no evidence</span><strong><?= $false ?></strong></div>
                <a class="download" download="fact_check_report.csv" href="<?= csv_data_uri($report) ?>">Download CSV</a>
            </section>

            <section class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Page</th>
                            <th>Claim</th>
                            <th>Signals</th>
                            <th>Verdict</th>
                            <th>Confidence</th>
                            <th>Reason</th>
                            <th>Evidence</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report as $row): ?>
                            <tr>
                                <td><?= h((string) $row['page']) ?></td>
                                <td><?= h($row['claim']) ?></td>
                                <td><?= h($row['signals']) ?></td>
                                <td><span class="chip <?= str_contains($row['verdict'], 'Verified') ? 'ok' : (str_contains($row['verdict'], 'False') ? 'bad' : 'warn') ?>"><?= h($row['verdict']) ?></span></td>
                                <td><?= h((string) $row['confidence']) ?>%</td>
                                <td><?= h($row['reason']) ?></td>
                                <td><pre><?= h($row['evidence']) ?></pre></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php elseif ($claims): ?>
            <section class="table-wrap">
                <h2>Extracted claims</h2>
                <table>
                    <thead>
                        <tr>
                            <th>Page</th>
                            <th>Claim</th>
                            <th>Signals</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($claims as $claim): ?>
                            <tr>
                                <td><?= h((string) $claim['page']) ?></td>
                                <td><?= h($claim['claim']) ?></td>
                                <td><?= h($claim['signals']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <?php if ($textPreview): ?>
            <details class="preview">
                <summary>PDF text preview</summary>
                <p><?= h(substr($textPreview, 0, 6000)) ?></p>
            </details>
        <?php endif; ?>
    </main>
</body>
</html>
