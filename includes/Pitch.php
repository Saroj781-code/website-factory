<?php
declare(strict_types=1);

use Engine\Region;
use Engine\UrlRules;

/**
 * Pitch messages for prospects (Phase 6A-2): templates in three languages and three styles,
 * filled with the prospect's details. The message is always opened in WhatsApp by a person —
 * nothing is sent from here.
 *
 * Merge fields: {business} {city} {rating} {reviews} {demo_link} {price} {my_name} {my_phone}
 * A part in [[double brackets]] is left out when a field inside it is empty
 * ("[[Your {rating}★ rating …]]" disappears for a business without a rating).
 *
 * Settings (app_settings "pitch"): my_name, my_phone, price (per region), optout (per language),
 * templates (only the ones that were edited), daily_limit.
 */
final class Pitch
{
    public const LANGUAGES = ['en' => 'English', 'hi' => 'Hindi', 'or' => 'Odia'];
    public const STYLES = ['short' => 'Short', 'detailed' => 'Detailed', 'offer' => 'Offer'];
    public const FIELDS = ['business', 'city', 'rating', 'reviews', 'demo_link', 'price', 'my_name', 'my_phone'];
    public const MAX_LENGTH = 1800;

    public static function defaults(): array
    {
        return [
            'my_name' => '',
            'my_phone' => '',
            'price' => ['IN' => '', 'SA' => ''],
            'daily_limit' => 25,
            'language' => 'en',
            'optout' => [
                'en' => 'If you are not interested, just tell me and I will not message again.',
                'hi' => 'रुचि न हो तो बता दीजिए, दोबारा मैसेज नहीं करूँगा।',
                'or' => 'ଆଗ୍ରହ ନଥିଲେ କହିଦିଅନ୍ତୁ, ଆଉ ମେସେଜ୍ କରିବି ନାହିଁ।',
            ],
            'templates' => [
                'en' => [
                    'short' => "Hello! I am {my_name}. I made a sample website for {business}:\n{demo_link}\n\n[[Your {rating}★ rating on Google ({reviews} reviews) deserves a proper website. ]]Have a look — if you like it, I can make it live with your own photos and details.",
                    'detailed' => "Hello! I am {my_name}. I build websites for small businesses.\n\nI saw that {business}[[ in {city}]] does not have its own website[[, although it has a {rating}★ rating on Google with {reviews} reviews]]. So I made a sample for you:\n{demo_link}\n\nYour name, phone number, address and directions are already in it. With your own photos and timings it can be live in 2–3 days.[[ It starts at {price}.]]\n\nMay I show you how it would look with your details?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "Hello! A sample website for {business} is ready:\n{demo_link}\n\nThis week: your own website with your photos, a WhatsApp button and Google Maps directions[[ for {price}]] — live in 3 days.\n\nReply YES and I will call you.\n— {my_name}[[, {my_phone}]]",
                ],
                'hi' => [
                    'short' => "नमस्ते! मैं {my_name} हूँ। मैंने {business} के लिए एक सैंपल वेबसाइट बनाई है:\n{demo_link}\n\n[[Google पर आपकी {rating}★ रेटिंग ({reviews} रिव्यू) है — इसके साथ एक अच्छी वेबसाइट भी होनी चाहिए। ]]एक बार देख लीजिए — पसंद आए तो आपकी अपनी फ़ोटो और जानकारी के साथ इसे चालू कर दूँगा।",
                    'detailed' => "नमस्ते! मैं {my_name} हूँ। मैं छोटे व्यवसायों के लिए वेबसाइट बनाता हूँ।\n\nमैंने देखा कि[[ {city} के]] {business} की अपनी वेबसाइट नहीं है[[, जबकि Google पर आपकी {rating}★ रेटिंग और {reviews} रिव्यू हैं]]। इसलिए मैंने आपके लिए एक सैंपल बनाया है:\n{demo_link}\n\nइसमें आपका नाम, फ़ोन नंबर, पता और रास्ता (Directions) पहले से है। आपकी अपनी फ़ोटो और समय डालकर यह 2–3 दिन में चालू हो सकती है।[[ शुरुआती कीमत {price} है।]]\n\nक्या मैं दिखाऊँ कि आपकी जानकारी के साथ यह कैसी दिखेगी?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "नमस्ते! {business} के लिए एक सैंपल वेबसाइट तैयार है:\n{demo_link}\n\nइस हफ़्ते का ऑफ़र: आपकी फ़ोटो, WhatsApp बटन और Google Maps रास्ते के साथ आपकी अपनी वेबसाइट[[ सिर्फ़ {price} में]] — 3 दिन में चालू।\n\nYES लिखकर भेजिए, मैं आपको कॉल करूँगा।\n— {my_name}[[, {my_phone}]]",
                ],
                'or' => [
                    'short' => "ନମସ୍କାର! ମୁଁ {my_name}। ମୁଁ {business} ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ତିଆରି କରିଛି:\n{demo_link}\n\n[[Google ରେ ଆପଣଙ୍କର {rating}★ ରେଟିଂ ({reviews} ରିଭ୍ୟୁ) ଅଛି — ଏହା ସହ ଏକ ଭଲ ୱେବସାଇଟ୍ ମଧ୍ୟ ରହିବା ଉଚିତ। ]]ଥରେ ଦେଖନ୍ତୁ — ପସନ୍ଦ ହେଲେ ଆପଣଙ୍କ ନିଜ ଫଟୋ ଓ ତଥ୍ୟ ସହ ଏହାକୁ ଚାଲୁ କରିଦେବି।",
                    'detailed' => "ନମସ୍କାର! ମୁଁ {my_name}। ମୁଁ ଛୋଟ ବ୍ୟବସାୟ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ।\n\nମୁଁ ଦେଖିଲି[[ {city} ର]] {business} ର ନିଜର ୱେବସାଇଟ୍ ନାହିଁ[[, ଯଦିଓ Google ରେ ଆପଣଙ୍କର {rating}★ ରେଟିଂ ଓ {reviews} ରିଭ୍ୟୁ ଅଛି]]। ତେଣୁ ମୁଁ ଆପଣଙ୍କ ପାଇଁ ଏକ ନମୁନା ତିଆରି କରିଛି:\n{demo_link}\n\nଏଥିରେ ଆପଣଙ୍କ ନାମ, ଫୋନ୍ ନମ୍ବର, ଠିକଣା ଓ ରାସ୍ତା (Directions) ଆଗରୁ ଅଛି। ଆପଣଙ୍କ ନିଜ ଫଟୋ ଓ ସମୟ ଦେଲେ ଏହା 2–3 ଦିନରେ ଚାଲୁ ହୋଇପାରିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n\nଆପଣଙ୍କ ତଥ୍ୟ ସହ ଏହା କିପରି ଦେଖାଯିବ, ମୁଁ ଦେଖାଇବି କି?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "ନମସ୍କାର! {business} ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ:\n{demo_link}\n\nଏହି ସପ୍ତାହର ଅଫର୍: ଆପଣଙ୍କ ଫଟୋ, WhatsApp ବଟନ୍ ଓ Google Maps ରାସ୍ତା ସହ ଆପଣଙ୍କ ନିଜ ୱେବସାଇଟ୍[[ ମାତ୍ର {price} ରେ]] — 3 ଦିନରେ ଚାଲୁ।\n\nYES ଲେଖି ପଠାନ୍ତୁ, ମୁଁ ଆପଣଙ୍କୁ କଲ୍ କରିବି।\n— {my_name}[[, {my_phone}]]",
                ],
            ],
        ];
    }

    public static function settings(): array
    {
        $d = self::defaults();
        $saved = AppSettings::get('pitch', []);
        $saved = is_array($saved) ? $saved : [];
        $s = array_replace($d, array_intersect_key($saved, $d));
        $s['price'] = array_replace($d['price'], is_array($saved['price'] ?? null) ? $saved['price'] : []);
        $s['optout'] = array_replace($d['optout'], is_array($saved['optout'] ?? null) ? $saved['optout'] : []);
        foreach ($d['templates'] as $lang => $styles) {
            foreach ($styles as $style => $text) {
                $own = $saved['templates'][$lang][$style] ?? '';
                $s['templates'][$lang][$style] = is_string($own) && trim($own) !== '' ? $own : $text;
            }
        }
        $s['daily_limit'] = max(1, min(500, (int) $s['daily_limit']));
        $s['language'] = isset(self::LANGUAGES[$s['language']]) ? $s['language'] : 'en';
        return $s;
    }

    /** The language a prospect's message opens in: English in the Gulf countries, otherwise the one chosen in Settings. */
    public static function languageFor(array $p, ?array $settings = null): string
    {
        return in_array($p['country'] ?? '', ProspectRules::GULF, true) ? 'en' : ($settings ?? self::settings())['language'];
    }

    /** What stands in the way of a pitch for this prospect ('' = nothing). Checked on the server before every send. */
    public static function blocker(array $p): string
    {
        return match (true) {
            $p['stage'] === 'dnc' => 'Do not contact — no message is made for this business.',
            in_array($p['stage'], ['won', 'lost'], true) => 'This prospect is ' . ProspectRepository::STAGES[$p['stage']] . '.',
            $p['site_id'] === null || ProspectDemo::link($p) === '' => 'Make its demo first — the message carries the demo link.',
            ProspectDemo::expired($p) => 'Its demo has expired.',
            default => '',
        };
    }

    /** The values of the merge fields for a prospect. */
    public static function values(array $p, ?array $settings = null): array
    {
        $s = $settings ?? self::settings();
        return [
            'business' => (string) $p['name'],
            'city' => (string) ($p['city'] ?? ''),
            'rating' => $p['rating'] !== null && (float) $p['rating'] > 0 ? rtrim(rtrim(number_format((float) $p['rating'], 1), '0'), '.') : '',
            'reviews' => (int) ($p['review_count'] ?? 0) > 0 ? (string) (int) $p['review_count'] : '',
            'demo_link' => ProspectDemo::link($p),
            'price' => trim((string) ($s['price'][$p['country'] === 'SA' ? 'SA' : 'IN'] ?? '')),
            'my_name' => trim((string) $s['my_name']),
            'my_phone' => trim((string) $s['my_phone']),
        ];
    }

    /** The message for a prospect: template + values + the opt-out line at the end. */
    public static function render(array $p, string $lang, string $style, ?array $settings = null): string
    {
        $s = $settings ?? self::settings();
        $lang = isset(self::LANGUAGES[$lang]) ? $lang : self::languageFor($p, $s);
        $style = isset(self::STYLES[$style]) ? $style : 'short';
        $text = self::fill((string) $s['templates'][$lang][$style], self::values($p, $s));
        $optout = trim((string) $s['optout'][$lang]);
        return mb_substr(trim($text . ($optout !== '' ? "\n\n" . $optout : '')), 0, self::MAX_LENGTH);
    }

    /** Fill a template. [[…]] parts with an empty field are dropped; unknown {tokens} stay as they are. */
    public static function fill(string $template, array $values): string
    {
        $map = [];
        foreach (self::FIELDS as $f) {
            $map['{' . $f . '}'] = (string) ($values[$f] ?? '');
        }
        $text = (string) preg_replace_callback('/\[\[(.*?)\]\]/su', function ($m) use ($map) {
            foreach ($map as $token => $value) {
                if ($value === '' && str_contains($m[1], $token)) {
                    return '';
                }
            }
            return $m[1];
        }, $template);
        $text = strtr($text, $map);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", str_replace("\r", '', $text));
        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /**
     * wa.me link for a prospect with the message filled in, or '' when it has no number WhatsApp
     * can use (a landline, a number that is not valid in its country).
     */
    public static function whatsappUrl(array $p, string $message): string
    {
        Region::set(Region::get($p['country'] === 'SA' ? 'SA' : 'IN'));
        $number = '';
        // A number given as WhatsApp is trusted (WhatsApp Business also runs on landlines); the plain phone only when it is a mobile.
        foreach (['whatsapp' => (string) $p['whatsapp'], 'phone' => (string) $p['phone']] as $field => $candidate) {
            $kind = trim($candidate) !== '' ? Engine\PhoneRules::kind($candidate) : null;
            if ($kind !== null && ($field === 'whatsapp' || $kind === Engine\PhoneRules::MOBILE) && ($digits = UrlRules::whatsappNumber($candidate)) !== '') {
                $number = $digits;
                break;
            }
        }
        return $number !== '' ? 'https://wa.me/' . $number . '?text=' . rawurlencode(mb_substr($message, 0, self::MAX_LENGTH)) : '';
    }

    /** Businesses messaged for the first time today. */
    public static function sentToday(): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM prospects WHERE sent_at >= ? AND sent_at < ?', [date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', time() + 86400)]);
    }

    /**
     * Record that a message was opened in WhatsApp (or copied) for a prospect.
     * @return bool true when this was the first message to this business
     */
    public static function markSent(array $p, string $message, string $lang, string $style, string $via): bool
    {
        $first = $p['sent_at'] === null;
        DB::run('UPDATE prospects SET sent_count = sent_count + 1, sent_at = COALESCE(sent_at, NOW()) WHERE id = ?', [(int) $p['id']]);
        ProspectRepository::log((int) $p['id'], 'pitch', ($first ? 'Pitch' : 'Message') . ' ' . ($via === 'copy' ? 'copied' : 'opened in WhatsApp') . ' (' . (self::LANGUAGES[$lang] ?? $lang) . ', ' . (self::STYLES[$style] ?? $style) . ')',
            ['text' => mb_substr($message, 0, self::MAX_LENGTH), 'lang' => $lang, 'style' => $style, 'via' => $via]);
        if (in_array($p['stage'], ['new', 'demo_ready'], true)) {
            ProspectRepository::setStage(ProspectRepository::find((int) $p['id']), 'sent');
        }
        return $first;
    }
}
