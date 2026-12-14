<?php
if (!defined('WHMCS')) { exit; }

if (!trait_exists('WhmcsProviderPublicDataV1', false)) {
    trait WhmcsProviderPublicDataV1
    {
        public static function publicPayload($value)
        {
            if (is_object($value)) { $value = (array) $value; }
            if (!is_array($value)) { return is_string($value) ? self::redactText($value) : $value; }

            $clean = [];
            foreach ($value as $key => $item) {
                if (preg_match('/^native(?:_guard)?$|pass|secret|token|ticket|authorization|cookie|api.?key|client.?key|private.?key|credential|idempotency|session.?id|socket.?hash|(?:wss|viewer|login|console|websocket|vnc).?url/i', (string) $key)) {
                    continue;
                }
                if (is_string($item) && in_array($key, ['log', 'event'], true)
                    && preg_match('/password|credential|secret|token|api.?key|client.?key/i', $item)) {
                    $clean[$key] = '[Credential-related provider event redacted]';
                    continue;
                }
                $clean[$key] = self::publicPayload($item);
            }
            return $clean;
        }

        public static function redactText($text)
        {
            $text = preg_replace('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----.*?(?:-----END (?:[A-Z0-9]+ )*PRIVATE KEY-----|\z)/s', '[private key redacted]', (string) $text);
            $text = preg_replace('/\b(?:set-cookie|cookie|(?:proxy[_ -]?)?authorization)["\']?\s*[:=][^\r\n]*/i', '[header redacted]', $text);
            $text = preg_replace('~\b(?:wss?://[^\s"\']+|https?://[^\s/"\']+@[^\s"\']+)~i', '[private URL redacted]', $text);
            $text = preg_replace('/\bBearer[ \t]+[^\s"\']+/i', 'Bearer [redacted]', $text);
            // A quoted secret may contain escaped quotes, whitespace, or embedded field names.
            $pattern = '\b(?:(?:root|vnc|socket)[_ -]?)?pass(?:word|wd)?\b|(?:api|client|private)[_ -]?key|(?:access[_ -]?|refresh[_ -]?)?token|secret|ticket|(?:viewer|login|console|vnc|websocket)[_ -]?url|session[_ -]?id|socket[_ -]?hash|credential|signature';
            return preg_replace('~\b(' . $pattern . ')["\']?\s*[:=]\s*(?:"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\S+)~i', '$1=[redacted]', $text) ?? '[redacted]';
        }
    }
}
