<?php
/**
 * WhatsApp — a chat that opens with the message already written.
 *
 * The clinic has no WhatsApp service of its own, so nothing is sent from here:
 * link() opens WhatsApp on the computer or the phone of whoever clicks, and they
 * press send.
 */
class WhatsApp
{
    /**
     * A phone as wa.me wants it (9647501234567), or '' when it is no mobile: a
     * landline, a word («نیە») or a number with digits missing has no WhatsApp.
     */
    public static function number(?string $phone): string
    {
        $phone = strtr((string)$phone, array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
            array_merge(range('0', '9'), range('0', '9'))
        ));
        $phone = preg_replace('/[\s.\-()]+/u', '', $phone);
        if (preg_match('/(?<!\d)(?:(?:00|\+)?9640?|0)?(7\d{9})(?!\d)/', $phone, $m)) {
            return '964' . $m[1];
        }
        // a patient from abroad, written with its country code
        return preg_match('/^(?:\+|00)([1-9]\d{8,13})$/', $phone, $m) && strpos($m[1], '964') !== 0 ? $m[1] : '';
    }

    /** The first of a patient's phones that can have WhatsApp, or ''. */
    public static function firstNumber(?string ...$phones): string
    {
        foreach ($phones as $phone) {
            if (($number = self::number($phone)) !== '') {
                return $number;
            }
        }
        return '';
    }

    public static function link(string $number, string $text): string
    {
        return 'https://wa.me/' . $number . '?text=' . rawurlencode($text);
    }
}
