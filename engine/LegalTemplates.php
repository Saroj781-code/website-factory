<?php
declare(strict_types=1);

namespace Engine;

/**
 * Starting texts for Privacy policy, Terms and Refund policy of a small Indian business
 * website. Written with placeholders ({business}, {email} …) so they follow Business info;
 * contact lines are only added for details that exist. A starting point, not legal advice.
 */
final class LegalTemplates
{
    /** key => [title, slug] */
    public const PAGES = [
        'privacy' => ['Privacy policy', 'privacy-policy'],
        'terms'   => ['Terms and conditions', 'terms-and-conditions'],
        'refund'  => ['Refund and cancellation policy', 'refund-policy'],
    ];

    /** Business types that sell things / take orders: Refund page is ticked by default. */
    public const REFUND_DEFAULT = ['shop', 'restaurant'];

    /**
     * @param array $info    site_info row (to know which contact details exist)
     * @param bool  $tracking the site uses analytics / pixel
     * @return array{title: string, slug: string, body: string} body: HTML for the richtext field
     */
    public static function build(string $key, string $businessType, array $info, bool $tracking): array
    {
        [$title, $slug] = self::PAGES[$key];
        $body = match ($key) {
            'privacy' => self::privacy($tracking),
            'terms'   => self::terms($businessType),
            'refund'  => self::refund($businessType),
        };
        $body .= self::contact($info);
        if (trim((string) ($info['city'] ?? '')) === '' && trim((string) ($info['client_city'] ?? '')) === '') {
            $body = str_replace('Courts at {city} have jurisdiction.', 'Courts in ' . Region::current()->country_name . ' have jurisdiction.', $body);
        }
        return ['title' => $title, 'slug' => $slug, 'body' => $body];
    }

    private static function privacy(bool $tracking): string
    {
        return '<p>This policy explains what information {business} collects when you visit this website or contact us, and how we use it.</p>'
            . '<h3>What we collect</h3><ul>'
            . '<li><strong>Details you give us</strong> — your name, phone number, email address and message when you call, WhatsApp, email or fill in a form on this website.</li>'
            . '<li><strong>Order and booking details</strong> — what you ask for, delivery address and timing, when you place an order or book with us.</li>'
            . ($tracking
                ? '<li><strong>Website usage</strong> — pages visited, device and browser type and approximate location, collected by analytics tools (such as Google Analytics or Meta Pixel) using cookies.</li>'
                : '<li><strong>Website usage</strong> — this website does not use tracking cookies. Our hosting provider may keep standard server logs (IP address, browser, time of visit) for security.</li>')
            . '</ul>'
            . '<h3>How we use it</h3><ul>'
            . '<li>To reply to you, and to deliver, confirm or change your order or appointment.</li>'
            . '<li>To send you information you asked for. We send offers only if you have agreed, and you can say "stop" at any time.</li>'
            . '<li>To keep records we are required to keep by law (for example, bills and tax records).</li>'
            . ($tracking ? '<li>To understand how visitors use the website and improve it.</li>' : '')
            . '</ul>'
            . '<h3>Sharing</h3><p>We do not sell or rent your personal information. We share it only with people who help us serve you (for example, a delivery partner or payment provider), and when the law requires it.</p>'
            . '<h3>How long we keep it</h3><p>We keep your details only as long as needed for the purpose above, or as long as the law requires.</p>'
            . '<h3>Your rights</h3><p>Under ' . Region::current()->privacy_law . ' you can ask us what information we hold about you, ask us to correct or delete it, and withdraw your consent. Contact us using the details below.</p>'
            . '<h3>Changes</h3><p>We may update this policy. The date at the top shows when it was last changed.</p>';
    }

    private static function terms(string $type): string
    {
        $offer = match ($type) {
            'restaurant' => 'Menu items, prices and availability may change without notice. Photos are for illustration; the dish served may look slightly different.',
            'shop'       => 'Products, prices and stock may change without notice. Colours in photos may look slightly different on your screen.',
            'salon', 'clinic', 'hospital', 'gym' => 'Services, timings and prices may change without notice. Results of treatments and services can differ from person to person.',
            default      => 'Services, products and prices may change without notice. Photos are for illustration.',
        };
        return '<p>By using this website of {business} you agree to these terms.</p>'
            . '<h3>Information on this website</h3><p>' . $offer . ' Prices are in ' . Region::current()->currency_name . '. We try to keep everything correct, but mistakes can happen; the price and details confirmed by us at the time of your order or booking apply.</p>'
            . '<h3>Orders and bookings</h3><p>An order or booking is confirmed only when we confirm it by phone, WhatsApp, email or bill. We may refuse or cancel an order or booking, for example if an item is not available or details are incorrect; any amount you have paid for it will then be refunded.</p>'
            . '<h3>Payments</h3><p>Payments are accepted by the methods we tell you at the time of ordering. Online payments are handled by the payment provider; we do not store your card or bank details.</p>'
            . '<h3>Use of the website</h3><p>Do not misuse this website, try to break into it, or copy its text, photos or logo for commercial use without our written permission.</p>'
            . '<h3>Links</h3><p>Links to other websites (maps, social media, payment pages) are for your convenience. We are not responsible for their content or policies.</p>'
            . '<h3>Liability</h3><p>To the extent the law allows, {business} is not liable for indirect losses arising from the use of this website. Nothing in these terms limits your rights as a consumer under the law.</p>'
            . '<h3>Governing law</h3><p>These terms are governed by ' . Region::current()->law . '. Courts at {city} have jurisdiction.</p>';
    }

    private static function refund(string $type): string
    {
        $specific = match ($type) {
            'restaurant' => '<h3>Food orders</h3><ul>'
                . '<li>You can cancel an order free of charge before we start preparing it. Once cooking has started, the order cannot be cancelled.</li>'
                . '<li>If an item is missing, wrong or not fit to eat, tell us within 1 hour of delivery with a photo. We will replace it or refund that item.</li>'
                . '<li>Table bookings can be cancelled or changed at any time before the booking time; please let us know as early as possible.</li></ul>',
            'shop' => '<h3>Returns and exchanges</h3><ul>'
                . '<li>If a product arrives damaged, defective or different from what you ordered, tell us within 7 days of delivery with photos. We will replace it or refund it.</li>'
                . '<li>Items must be unused and in their original packaging. Perishable goods, personal-care items and custom-made products cannot be returned unless they arrive damaged.</li>'
                . '<li>Orders can be cancelled free of charge before they are dispatched.</li></ul>',
            default => '<h3>Appointments and services</h3><ul>'
                . '<li>You can cancel or reschedule an appointment free of charge up to 4 hours before its time.</li>'
                . '<li>Advance payments for appointments cancelled in time are refunded in full, or kept as credit for your next visit if you prefer.</li>'
                . '<li>If you are not satisfied with a service, tell us within 3 days and we will do our best to put it right.</li></ul>',
        };
        return '<p>This policy explains how cancellations and refunds work at {business}.</p>'
            . $specific
            . '<h3>How refunds are paid</h3><p>Approved refunds are paid back to the original payment method (or ' . Region::current()->refund_method . ' for cash payments) within 7 working days. Your bank may take a few more days to show it.</p>'
            . '<h3>How to ask</h3><p>Contact us with your name, the date of your order or visit, and the reason. We reply within 2 working days.</p>';
    }

    /** "Contact us" block with the details that exist now (as placeholders, so they stay current). */
    private static function contact(array $info): string
    {
        $lines = ['<strong>{business}</strong>'];
        if (trim((string) ($info['address'] ?? '')) !== '') {
            $lines[] = '{address}';
        }
        $phones = $info['phones_json'] ?? [];
        if ((is_array($phones) && $phones) || (is_string($phones) && trim($phones, '[] ') !== '')) {
            $lines[] = 'Phone: {phone}';
        }
        if (trim((string) ($info['whatsapp'] ?? '')) !== '') {
            $lines[] = 'WhatsApp: {whatsapp}';
        }
        if (trim((string) ($info['email'] ?? '')) !== '') {
            $lines[] = 'Email: {email}';
        }
        return '<h3>Contact us</h3><p>' . implode('<br>', $lines) . '</p>';
    }
}
