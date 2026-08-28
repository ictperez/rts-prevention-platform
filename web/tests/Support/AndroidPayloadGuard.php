<?php

declare(strict_types=1);

namespace Rts\Tests\Support;

/**
 * A faithful PHP transcription of the device's `PayloadGuard` and `Ids`.
 *
 * `android-gateway/gateway-core/.../guard/PayloadGuard.kt` and
 * `.../util/Ids.kt`, member for member. It exists so the PHP tests can run the
 * **device's own admission rules** over a real PHP response, rather than
 * asserting that the response looks reasonable to somebody who read the
 * contract document.
 *
 * That distinction matters here more than anywhere else in the suite. The
 * device does not tolerate a payload carrying business data: `JsonCodec`
 * rejects it outright before mapping, so a leased message the platform thinks
 * is fine but the guard refuses would fail on a handset and nowhere else -
 * which is precisely the class of bug this repository cannot afford to discover
 * on hardware.
 *
 * **If `PayloadGuard.kt` changes, this file must change with it.** It is a
 * copy, and a copy that has drifted is worse than no copy at all.
 */
final class AndroidPayloadGuard
{
    /** @var list<string> transcribed from PayloadGuard.FORBIDDEN_FIELDS */
    public const FORBIDDEN_FIELDS = [
        // order identity and content
        'orderid', 'ordernumber', 'orderreference', 'orderref', 'orderitems',
        'ordervalue', 'ordertotal', 'ordersummary', 'itemsummary', 'lineitems',
        'sku', 'quantity', 'codamount', 'totalamount', 'currency', 'paymentmethod',
        // customer identity
        'customerid', 'customername', 'customer', 'recipientname', 'fullname',
        'firstname', 'lastname', 'contactname', 'pancakecustomerid', 'pancakeorderid',
        // location
        'address', 'addressline1', 'addressline2', 'barangay', 'city',
        'municipality', 'province', 'postcode', 'zipcode', 'deliveryaddress',
        // platform-domain data that belongs only in the cloud
        'lifecyclestate', 'rtsrisklevel', 'rtsriskscore', 'riskscore', 'riskreasons',
        'intent', 'intents', 'classification', 'confidence',
        'interventionid', 'conversationid', 'shipmentid', 'waybillno', 'trackingnumber',
        'templateid', 'templatecategory', 'templateversion', 'messageclass',
        'expectedreplycontext', 'consentstatus', 'suppressionstatus',
    ];

    public const MAX_BODY_CHARS = 1600;
    public const MAX_SEGMENTS = 10;

    /**
     * Every forbidden key in a decoded payload, nested included.
     *
     * @return list<string> empty means clean
     */
    public static function findForbiddenFields(mixed $payload, string $path = ''): array
    {
        $found = [];

        if (!is_array($payload)) {
            return $found;
        }

        if (array_is_list($payload)) {
            foreach ($payload as $index => $value) {
                $found = [...$found, ...self::findForbiddenFields($value, $path . '[' . $index . ']')];
            }

            return $found;
        }

        foreach ($payload as $key => $value) {
            $here = $path === '' ? (string) $key : $path . '.' . $key;
            if (in_array(self::canonical((string) $key), self::FORBIDDEN_FIELDS, true)) {
                $found[] = $here;
            }
            $found = [...$found, ...self::findForbiddenFields($value, $here)];
        }

        return $found;
    }

    /** `Ids.isCloudMessageId`: the device must never accept an id it could mint. */
    public static function isCloudMessageId(?string $value): bool
    {
        return $value !== null
            && str_starts_with($value, 'msg_')
            && strlen($value) >= 5
            && strlen($value) <= 128;
    }

    /**
     * `PayloadGuard.isAcceptableOutbound`, over the wire form of a message.
     *
     * @param array<string,mixed> $message as the lease response carries it
     */
    public static function isAcceptableOutbound(array $message): bool
    {
        if (!self::isCloudMessageId(is_string($message['message_id'] ?? null) ? $message['message_id'] : null)) {
            return false;
        }
        if (trim((string) ($message['correlation_id'] ?? '')) === '') {
            return false;
        }

        $to = (string) ($message['to'] ?? '');
        if ($to === '' || strlen($to) > 32) {
            return false;
        }

        $digits = str_starts_with($to, '+') ? substr($to, 1) : $to;
        if ($digits === '' || !ctype_digit($digits)) {
            return false;
        }

        $body = (string) ($message['body'] ?? '');
        if ($body === '' || strlen($body) > self::MAX_BODY_CHARS) {
            return false;
        }

        $segments = $message['segments_expected'] ?? 1;
        if (!is_int($segments) || $segments < 1 || $segments > self::MAX_SEGMENTS) {
            return false;
        }

        return ($message['expires_at'] ?? null) !== null;
    }

    private static function canonical(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $key) ?? '');
    }
}
