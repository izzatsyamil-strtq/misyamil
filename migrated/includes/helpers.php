<?php

declare(strict_types=1);

/**
 * Utility Functions (migrated from PHP 5.x to PHP 8.3).
 *
 * This is a PHP 8 compatibility pass only: removed/deprecated APIs are replaced
 * and type declarations added, while observable behaviour is preserved.
 * Business-rule issues (MED-103) and logging redaction are intentionally
 * left for separate, reviewed changes.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Trim user input.
 *
 * PHP 8: get_magic_quotes_gpc() was removed in PHP 8.0 (it always returned false
 * since PHP 5.4), so the stripslashes() branch was dead code and is dropped.
 * A null value is treated as '' to avoid the PHP 8.1 trim(null) deprecation,
 * matching the legacy result of trim(null) === ''.
 */
function sanitize_input(?string $value): string
{
    return trim($value ?? '');
}

/**
 * Escape a value for HTML output. Non-scalar values (null, arrays) render as ''.
 *
 * Under strict_types htmlspecialchars() accepts only a string. PDO
 * (ATTR_STRINGIFY_FETCHES=false, native prepares) returns INT columns as int and
 * nullable columns as null. Passing null to htmlspecialchars() is also deprecated since PHP 8.1.
 */
function e(mixed $value): string
{
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Read a trimmed string from a request array ($_GET, $_POST, $_SERVER).
 * A missing key (Warning since PHP 8.0) or a non-string value such as `?q[]=x` returns ''.
 *
 * @param array<array-key, mixed> $source
 */
function request_string(array $source, string $key): string
{
    $value = $source[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

/**
 * Validate an email address.
 *
 * PHP 8: eregi() (removed in PHP 7.0) replaced with preg_match() using the same pattern.
 * The `i` modifier reproduces eregi()'s case-insensitivity; the `D` modifier makes `$`
 * match only at the true end of the string, as POSIX `$` did (no trailing "\n" allowed).
 */
function validate_email_legacy(string $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/iD', $email) === 1;
}

/**
 * Validate a phone number.
 *
 * PHP 8: ereg() (removed in PHP 7.0) replaced with preg_match().
 * Note: in the POSIX original, the `\` inside `[0-9\-]` was a literal backslash, so
 * backslashes were unintentionally accepted. The PCRE class `[0-9-]` accepts only
 * digits and hyphens, which is the evident intent.
 */
function validate_phone_legacy(string $phone): bool
{
    return preg_match('/^\+?[0-9-]{7,18}$/D', $phone) === 1;
}

/**
 * Parse comma-separated tags.
 *
 * PHP 8: split() (removed in PHP 7.0) replaced with explode(); the delimiter
 * was a plain comma, so no regex is needed.
 *
 * @return list<string>
 */
function parse_tags_legacy(?string $tag_string): array
{
    // empty() kept deliberately: legacy behaviour returns [] for null, '' and '0'.
    if (empty($tag_string)) {
        return [];
    }

    return explode(',', $tag_string);
}

/**
 * Format a tags list.
 *
 * PHP 8: implode($pieces, $glue) argument order was removed in PHP 8.0;
 * now implode($glue, $pieces).
 *
 * @param array<int|string, scalar|null> $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 *
 * PHP 8: $discount_percent previously declared a default (= 0) before the required
 * $subtotal, which is deprecated since PHP 8.0. That default could never be used
 * positionally, so it is removed. Parameter names and order are unchanged, so both
 * positional callers (public/billing.php) and named-argument callers keep working.
 *
 * The arithmetic below is intentionally unchanged.
 * BUSINESS BUG (Ticket MED-103, open with Finance): tax is applied BEFORE deducting
 * insurance coverage, and total_due is not guarded against going negative.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0.0,
    float $tax_rate = TAX_RATE,
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt a sensitive patient note.
 *
 * PHP 8: the mcrypt extension was removed in PHP 7.2. This is replaced with OpenSSL
 * configured to match the legacy mcrypt output byte-for-byte:
 *  - MCRYPT_RIJNDAEL_128 with the 23-byte LEGACY_CRYPTO_KEY: mcrypt NUL-padded the key
 *    to 24 bytes, i.e. AES-192. openssl_encrypt() NUL-pads short keys the same way.
 *  - mcrypt NUL-padded the plaintext to the 16-byte block size (no PKCS#7), reproduced
 *    here with OPENSSL_ZERO_PADDING plus manual NUL padding.
 *  - Same static IV derived from md5(LEGACY_CRYPTO_KEY).
 *
 * The insecure base64-only fallback is removed: on PHP 8 it would have silently
 * stored clinical notes as plaintext. A missing OpenSSL now fails loudly instead.
 *
 * SECURITY (follow-up, separate change): the static key and static IV are weak and
 * need replacing with a managed key and a random IV per message.
 */
function encrypt_note_legacy(string $plaintext): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL extension is required to encrypt patient notes.');
    }

    $block_size = 16;
    $iv         = substr(md5(LEGACY_CRYPTO_KEY), 0, $block_size);
    $padded_len = (int) ceil(max(strlen($plaintext), 1) / $block_size) * $block_size;
    $padded     = str_pad($plaintext, $padded_len, "\0");

    $ciphertext = openssl_encrypt(
        $padded,
        'aes-192-cbc',
        LEGACY_CRYPTO_KEY,
        OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
        $iv
    );

    if ($ciphertext === false) {
        throw new RuntimeException('Failed to encrypt patient note.');
    }

    return base64_encode($ciphertext);
}

/**
 * Application logger.
 *
 * PHP 8: type declarations added; output format unchanged.
 *
 * PCI DSS / PII HAZARD (Module 2, still open): logs raw context arrays to disk without
 * redacting national_id, card_number, or clinical notes. Needs a separate fix per
 * CLAUDE.md rule 2.
 *
 * @param array<string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $line      = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, json_encode($context));
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
