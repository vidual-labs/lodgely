<?php

namespace App\Domain\Ai\Support;

use App\Models\Lead;

/**
 * Masks lead-level PII before it is serialized into a prompt. Only used
 * for the `lead_qualification` kind — aggregate kinds (`report_view`)
 * never see lead rows.
 *
 * The contract: anything that could re-identify a person to a third-party
 * model should be masked. The lead's intent (message body, campaign
 * labels, ad context) is passed through because that is what the model
 * needs to reason about quality, but every free-text value first goes
 * through {@see redactText()}: email addresses, phone numbers and the
 * lead's own name are replaced wherever they appear in it.
 */
class Pseudonymizer
{
    /** @return array<string, mixed> */
    public function maskedLead(Lead $lead): array
    {
        return [
            'lead_ref'       => 'Lead #'.$lead->id,
            'email'          => $this->maskEmail($lead->email),
            'phone'          => $this->maskPhone($lead->phone),
            'message'        => $lead->message === null ? null : $this->redactText($lead->message, $this->nameParts($lead)),
            'client_name'    => $lead->client_name,
            'campaign_name'  => $lead->campaign_name,
            'campaign_id'    => $lead->campaign_id,
            'ad_name'        => $lead->ad_name,
            'adset_name'     => $lead->adset_name,
            'form_name'      => $lead->form_name,
            'platform'       => $lead->platform,
            'source'         => $lead->source,
            'is_organic'     => $lead->is_organic,
            'received_at'    => $lead->created_at?->toIso8601String(),
            'current_status' => $lead->status?->value,
            'current_priority' => $lead->priority?->value,
            'custom_answers' => $this->stripPiiKeys((array) ($lead->custom_answers ?? []), $this->identifyingValues($lead), $this->nameParts($lead)),
            'raw_payload'    => $this->stripPiiKeys((array) ($lead->raw_payload ?? []), $this->identifyingValues($lead), $this->nameParts($lead)),
        ];
    }

    public function maskEmail(?string $email): ?string
    {
        if (! $email) {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at < 1) {
            return '***';
        }
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $first  = mb_substr($local, 0, 1);

        return $first.'***@'.$domain;
    }

    public function maskPhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return '***';
        }
        $last = substr($digits, -2);
        $cc   = strlen($digits) > 4 ? substr($digits, 0, max(1, strlen($digits) - 9)) : '';

        return ($cc ? '+'.$cc.' ' : '').'*** '.$last;
    }

    /**
     * Drop anything from a raw source payload that identifies the person.
     *
     * Key names alone are not enough: OpenFlow (and any form builder with
     * generated field ids) keys answers by opaque ids like `field_1727…`, so
     * a key-name filter let the name, email and phone straight through to
     * the model. Three passes, applied recursively:
     *
     *  1. keys whose name says PII (name, email, phone, address, …) or that
     *     carry tracking identifiers (ip, user agent, click ids, cookies);
     *  2. string values equal to the lead's own name / email / phone, or to
     *     any word of the name (a separate "First name" answer);
     *  3. string values that *look* like an email address, a phone number or
     *     an inline file upload, whatever key they sit under.
     *
     * Form answers stored as `{question, answer}` pairs (custom_answers) only
     * ever have the keys "question" and "answer", so pass 1 never saw them:
     * a pair is dropped whole when its *question* asks for a name, contact
     * detail, address, ZIP code or birth date.
     *
     * Every other string is kept, but run through {@see redactText()}, so an
     * email, phone number or the lead's name inside free text is replaced.
     * Free text can still describe a person ("the tall guy from the bakery");
     * admins who need maximum safety should disable the lead kind.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $knownValues  identifying values of this lead (lower-cased)
     * @param  array{full: string, words: list<string>}|null  $nameParts  the lead's name, for redactText()
     * @return array<string, mixed>
     */
    public function stripPiiKeys(array $payload, array $knownValues = [], ?array $nameParts = null): array
    {
        $piiKey = '/(name|email|phone|tel|mobile|address|street|city|zip|postal|postcode|surname|firstname|lastname'
            .'|^ip$|ip_?address|user_?agent|referr?er|^fbc$|^fbp$|gclid|gbraid|wbraid|fbclid|cookie|calon)/i';

        $walk = function (array $arr) use (&$walk, $piiKey, $knownValues, $nameParts): array {
            $out = [];
            foreach ($arr as $key => $value) {
                if (is_string($key) && preg_match($piiKey, $key)) {
                    continue;
                }
                if (is_array($value)) {
                    if ($this->isPiiQuestion($value)) {
                        continue;
                    }
                    $out[$key] = $walk($value);
                    continue;
                }
                if (is_string($value) && $this->looksIdentifying($value, $knownValues)) {
                    continue;
                }
                $out[$key] = is_string($value) ? $this->redactText($value, $nameParts) : $value;
            }

            return $out;
        };

        return $walk($payload);
    }

    /**
     * Replace contact details and the lead's name wherever they appear in
     * free text: every email address with "[email]", every phone number
     * (8+ digits starting with "+" or "0", the way people write them) with
     * "[phone]", the full name (any case) and each word of it (as written,
     * capitalised, so "Will" is replaced but "we will" is not) with "[name]".
     *
     * @param  array{full: string, words: list<string>}|null  $nameParts
     */
    public function redactText(string $text, ?array $nameParts = null): string
    {
        $text = preg_replace('/[^\s@<>()"\',;:]+@[^\s@<>()"\',;:]+\.[^\s@<>()"\',;:]+/u', '[email]', $text) ?? $text;

        $text = preg_replace_callback(
            '/(?<![\w+])(?:\+|\(?0)[\d\s().\/-]{6,}\d/u',
            static fn (array $m) => preg_match_all('/\d/', $m[0]) >= 8
                && ! preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}$/', trim($m[0])) // a date like 01.12.2026
                ? '[phone]'
                : $m[0],
            $text,
        ) ?? $text;

        if ($nameParts !== null) {
            if ($nameParts['full'] !== '') {
                $text = preg_replace('/'.preg_quote($nameParts['full'], '/').'/iu', '[name]', $text) ?? $text;
            }
            foreach ($nameParts['words'] as $word) {
                $text = preg_replace('/(?<!\pL)'.preg_quote($word, '/').'(?!\pL)/u', '[name]', $text) ?? $text;
            }
        }

        return $text;
    }

    /**
     * Whether an array is a `{question, answer}` form pair whose question
     * asks for a name, a contact detail, an address, a ZIP code or a birth
     * date (English and German wording).
     *
     * @param  array<mixed>  $pair
     */
    private function isPiiQuestion(array $pair): bool
    {
        $question = $pair['question'] ?? $pair['label'] ?? null;
        if (! is_string($question) || ! array_key_exists('answer', $pair) && ! array_key_exists('value', $pair)) {
            return false;
        }

        return (bool) preg_match(
            '/(name|e-?mail|phone|telefon|mobil|handy|whatsapp|address|adresse|anschrift|street|stra(ß|ss)e|hausnummer'
            .'|zip|postal|post ?code|plz|postleitzahl|city|town|wohnort|birth|geburt|\bdob\b)/iu',
            $question,
        );
    }

    /**
     * The lead's name for {@see redactText()}: the full name and each word of
     * it with three or more letters, as written.
     *
     * @return array{full: string, words: list<string>}
     */
    private function nameParts(Lead $lead): array
    {
        $full = trim((string) $lead->full_name);
        $words = array_values(array_filter(
            preg_split('/\s+/u', $full) ?: [],
            static fn (string $w) => mb_strlen($w) >= 3,
        ));

        return ['full' => $full, 'words' => $words];
    }

    /**
     * @return list<string>
     */
    private function identifyingValues(Lead $lead): array
    {
        $values = [];
        foreach ([$lead->email, $lead->phone, $lead->full_name] as $value) {
            $value = mb_strtolower(trim((string) $value));
            if ($value !== '') {
                $values[] = $value;
            }
        }
        foreach (preg_split('/\s+/', mb_strtolower(trim((string) $lead->full_name))) ?: [] as $word) {
            if (mb_strlen($word) >= 2) {
                $values[] = $word;
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @param  list<string>  $knownValues
     */
    private function looksIdentifying(string $value, array $knownValues): bool
    {
        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return false;
        }
        if (in_array($normalized, $knownValues, true)) {
            return true;
        }
        // An email address anywhere in a short value.
        if (preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+/', $value) && mb_strlen($value) <= 254) {
            return true;
        }
        // A value that is only a phone number: digits plus the usual
        // separators, long enough not to be a budget, and not an ISO date.
        if (preg_match('/^\+?[\d\s().\/-]+$/', $value)
            && preg_match_all('/\d/', $value) >= 8
            && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value))) {
            return true;
        }
        // An inline file upload (OpenFlow stores uploads as data: URLs).
        return str_starts_with($normalized, 'data:');
    }
}
