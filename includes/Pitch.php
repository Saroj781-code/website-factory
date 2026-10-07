<?php
declare(strict_types=1);

use Engine\Region;
use Engine\UrlRules;

/**
 * Pitch messages for prospects (Phase 6A-2): templates in three languages and three styles,
 * filled with the prospect's details. The message is always opened in WhatsApp by a person —
 * nothing is sent from here.
 *
 * Merge fields: {business} {city} {rating} {reviews} {demo_link} {price} {my_name} {my_phone} {onboarding_link}
 * Besides the three pitch styles there are two follow-ups (Day 3, Day 7) and the welcome message after Won.
 * {if_seen} / {if_unseen} print nothing; inside [[…]] they keep that part only when the demo was / was not opened.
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
    /** Follow-ups after the first pitch (ProspectFollowups) and the message that goes with the onboarding link. */
    public const FOLLOWUPS = ['day3' => 'Day 3 follow-up', 'day7' => 'Day 7 follow-up'];
    public const WELCOME = ['welcome' => 'Welcome (after Won, with the onboarding link)'];
    public const FIELDS = ['business', 'city', 'rating', 'reviews', 'demo_link', 'price', 'my_name', 'my_phone', 'onboarding_link'];
    private const FLAGS = ['if_seen', 'if_unseen'];

    /** Every kind of message: key => label. */
    public static function kinds(): array
    {
        return self::STYLES + self::FOLLOWUPS + self::WELCOME;
    }
    public const MAX_LENGTH = 1800;

    public static function defaults(): array
    {
        $d = self::pitchDefaults();
        foreach (self::moreTemplates() as $lang => $texts) {
            $d['templates'][$lang] += $texts;
        }
        return $d;
    }

    /** Follow-ups and the welcome message, per language. */
    private static function moreTemplates(): array
    {
        return [
            'en' => [
                'day3' => "Hello! This is {my_name}, writing to you again. [[{if_seen}Thank you for looking at the sample website I made for {business}.]][[{if_unseen}Did you get a chance to look at the sample website I made for {business}?]]\n{demo_link}\n\nIf you would like anything changed in it, tell me — I can show it with your own photos.",
                'day7' => "Hello! This is {my_name}. I am writing one last time about the website for {business}:\n{demo_link}\n\nThe sample stays online for a few more days. If you want it[[ ({price})]], reply YES and I will call you. If not, no problem at all.",
                'welcome' => "Hello! Thank you for choosing us for the website of {business}.\n\nTo make it yours, please fill in this short form — your details, timings, logo and photos (about 10 minutes, on your phone):\n{onboarding_link}\n\nAs soon as it is in, I will show you the finished website.\n— {my_name}[[, {my_phone}]]",
            ],
            'hi' => [
                'day3' => "नमस्ते! मैं {my_name}, फिर से लिख रहा हूँ। [[{if_seen}{business} के लिए बनाई सैंपल वेबसाइट देखने के लिए धन्यवाद।]][[{if_unseen}क्या आपको {business} के लिए बनाई सैंपल वेबसाइट देखने का समय मिला?]]\n{demo_link}\n\nइसमें कोई बदलाव चाहिए तो बताइए — मैं इसे आपकी अपनी फ़ोटो के साथ दिखा सकता हूँ।",
                'day7' => "नमस्ते! मैं {my_name}। {business} की वेबसाइट के बारे में आख़िरी बार मैसेज कर रहा हूँ:\n{demo_link}\n\nयह सैंपल कुछ दिन और ऑनलाइन रहेगा। अगर आपको यह चाहिए[[ ({price})]], तो YES लिखकर भेजिए, मैं कॉल करूँगा। नहीं चाहिए तो कोई बात नहीं।",
                'welcome' => "नमस्ते! {business} की वेबसाइट के लिए हमें चुनने का धन्यवाद।\n\nइसे पूरी तरह आपका बनाने के लिए कृपया यह छोटा फ़ॉर्म भर दीजिए — आपकी जानकारी, समय, लोगो और फ़ोटो (फ़ोन पर लगभग 10 मिनट):\n{onboarding_link}\n\nजानकारी मिलते ही मैं आपको तैयार वेबसाइट दिखाऊँगा।\n— {my_name}[[, {my_phone}]]",
            ],
            'or' => [
                'day3' => "ନମସ୍କାର! ମୁଁ {my_name}, ପୁଣି ଥରେ ମେସେଜ୍ କରୁଛି। [[{if_seen}{business} ପାଇଁ ତିଆରି ନମୁନା ୱେବସାଇଟ୍ ଦେଖିଥିବାରୁ ଧନ୍ୟବାଦ।]][[{if_unseen}{business} ପାଇଁ ତିଆରି ନମୁନା ୱେବସାଇଟ୍ ଦେଖିବାକୁ ସମୟ ପାଇଲେ କି?]]\n{demo_link}\n\nଏଥିରେ କିଛି ବଦଳାଇବାକୁ ଚାହିଁଲେ କହନ୍ତୁ — ମୁଁ ଏହାକୁ ଆପଣଙ୍କ ନିଜ ଫଟୋ ସହ ଦେଖାଇପାରିବି।",
                'day7' => "ନମସ୍କାର! ମୁଁ {my_name}। {business} ର ୱେବସାଇଟ୍ ବିଷୟରେ ଶେଷ ଥର ମେସେଜ୍ କରୁଛି:\n{demo_link}\n\nଏହି ନମୁନା ଆଉ କିଛି ଦିନ ଅନଲାଇନ୍ ରହିବ। ଯଦି ଆପଣ ଏହା ଚାହାଁନ୍ତି[[ ({price})]], YES ଲେଖି ପଠାନ୍ତୁ, ମୁଁ କଲ୍ କରିବି। ନ ଚାହିଁଲେ କୌଣସି ଅସୁବିଧା ନାହିଁ।",
                'welcome' => "ନମସ୍କାର! {business} ର ୱେବସାଇଟ୍ ପାଇଁ ଆମକୁ ବାଛିଥିବାରୁ ଧନ୍ୟବାଦ।\n\nଏହାକୁ ସମ୍ପୂର୍ଣ୍ଣ ଆପଣଙ୍କର କରିବା ପାଇଁ ଦୟାକରି ଏହି ଛୋଟ ଫର୍ମ ପୂରଣ କରନ୍ତୁ — ଆପଣଙ୍କ ତଥ୍ୟ, ସମୟ, ଲୋଗୋ ଓ ଫଟୋ (ଫୋନ୍‌ରେ ପ୍ରାୟ 10 ମିନିଟ୍):\n{onboarding_link}\n\nତଥ୍ୟ ମିଳିବା ମାତ୍ରେ ମୁଁ ଆପଣଙ୍କୁ ପ୍ରସ୍ତୁତ ୱେବସାଇଟ୍ ଦେଖାଇବି।\n— {my_name}[[, {my_phone}]]",
            ],
        ];
    }

    private static function pitchDefaults(): array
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
    public static function blocker(array $p, string $kind = 'short'): string
    {
        if ($kind === 'welcome') { // goes to a client, with the onboarding link
            return match (true) {
                $p['stage'] === 'dnc' => 'Do not contact — no message is made for this business.',
                $p['stage'] !== 'won' => 'The welcome message is for a prospect that was Won.',
                ProspectConvert::onboardingUrl($p) === '' => 'There is no open onboarding link for its site (site → Details → Client onboarding link).',
                default => '',
            };
        }
        return match (true) {
            $p['stage'] === 'dnc' => 'Do not contact — no message is made for this business.',
            in_array($p['stage'], ['won', 'lost'], true) => 'This prospect is ' . ProspectRepository::STAGES[$p['stage']] . '.',
            $p['site_id'] === null || ProspectDemo::link($p) === '' => 'Make its demo first — the message carries the demo link.',
            ProspectDemo::expired($p) && !isset(self::FOLLOWUPS[$kind]) => 'Its demo has expired.', // a last follow-up keeps the demo 15 more days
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
            'onboarding_link' => ($p['stage'] ?? '') === 'won' ? ProspectConvert::onboardingUrl($p) : '',
            'if_seen' => (int) ($p['view_count'] ?? 0) > 0 ? '1' : '',
            'if_unseen' => (int) ($p['view_count'] ?? 0) > 0 ? '' : '1',
        ];
    }

    /** The message for a prospect: template + values + the opt-out line at the end. */
    public static function render(array $p, string $lang, string $style, ?array $settings = null): string
    {
        $s = $settings ?? self::settings();
        $lang = isset(self::LANGUAGES[$lang]) ? $lang : self::languageFor($p, $s);
        $style = isset(self::kinds()[$style]) ? $style : 'short';
        $text = self::fill((string) $s['templates'][$lang][$style], self::values($p, $s));
        $optout = $style === 'welcome' ? '' : trim((string) $s['optout'][$lang]); // a client is not asked to opt out
        return mb_substr(trim($text . ($optout !== '' ? "\n\n" . $optout : '')), 0, self::MAX_LENGTH);
    }

    /** Fill a template. [[…]] parts with an empty field are dropped; unknown {tokens} stay as they are. */
    public static function fill(string $template, array $values): string
    {
        $map = [];
        foreach (self::FIELDS as $f) {
            $map['{' . $f . '}'] = (string) ($values[$f] ?? '');
        }
        foreach (self::FLAGS as $f) { // decide about a [[…]] part, print nothing themselves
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
        $text = strtr($text, array_fill_keys(array_map(fn ($f) => '{' . $f . '}', self::FLAGS), '') + $map);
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
        $how = $via === 'copy' ? 'copied' : 'opened in WhatsApp';
        $meta = ['text' => mb_substr($message, 0, self::MAX_LENGTH), 'lang' => $lang, 'style' => $style, 'via' => $via];
        if ($style === 'welcome') {
            ProspectRepository::log((int) $p['id'], 'won', 'Welcome message with the onboarding link ' . $how . ' (' . (self::LANGUAGES[$lang] ?? $lang) . ')', $meta);
            return false;
        }
        if (isset(self::FOLLOWUPS[$style])) { // not a new contact; the date set by hand is done
            if (ProspectDemo::expired($p)) {
                ProspectFollowups::extend($p); // the link in the message must work
            }
            DB::run('UPDATE prospects SET sent_count = sent_count + 1, followups_sent = followups_sent + 1, next_followup = NULL, sent_at = COALESCE(sent_at, NOW()) WHERE id = ?', [(int) $p['id']]);
            ProspectRepository::log((int) $p['id'], 'followup', self::FOLLOWUPS[$style] . ' ' . $how . ' (' . (self::LANGUAGES[$lang] ?? $lang) . ')', $meta);
            return false;
        }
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
