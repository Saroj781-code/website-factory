<?php
declare(strict_types=1);
defined('WF_API') || exit;

/**
 * Every text of the public pages, in one place. To add a language (Odia, Arabic …): add its
 * code to LANGS and one more column to each line below. A missing translation falls back to English.
 */
final class Lang
{
    /** code => [name shown in the switcher, text direction] */
    public const LANGS = ['en' => ['English', 'ltr'], 'hi' => ['हिन्दी', 'ltr']];

    private static string $current = 'en';

    public static function set(string $code): void
    {
        self::$current = isset(self::LANGS[$code]) ? $code : 'en';
    }

    public static function current(): string
    {
        return self::$current;
    }

    public static function dir(): string
    {
        return self::LANGS[self::$current][1];
    }

    /** Text for a key; {name} style values are filled from $vars. */
    public static function t(string $key, array $vars = []): string
    {
        $row = self::TEXT[$key] ?? null;
        $text = $row[self::$current] ?? $row['en'] ?? $key;
        foreach ($vars as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /** Texts the page's script needs, in the current language. */
    public static function forScript(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = self::t($key);
        }
        return $out;
    }

    private const TEXT = [
        // ---- page
        'title'          => ['en' => 'Details for your website', 'hi' => 'आपकी वेबसाइट के लिए जानकारी'],
        'hello'          => ['en' => 'Details for the website of {name}', 'hi' => '{name} की वेबसाइट के लिए जानकारी'],
        'intro'          => ['en' => 'Fill in what you can — it takes about 10 minutes. Everything is saved as you go, so you can stop and come back with the same link.', 'hi' => 'जितना हो सके भरें — लगभग 10 मिनट लगेंगे। सब कुछ साथ-साथ सेव होता रहता है, इसलिए आप बीच में रुककर इसी लिंक से वापस आ सकते हैं।'],
        'valid_until'    => ['en' => 'This link works until {date}.', 'hi' => 'यह लिंक {date} तक चलेगा।'],
        'required_note'  => ['en' => 'Fields with * are needed.', 'hi' => '* वाले खाने ज़रूरी हैं।'],
        'saved'          => ['en' => 'Saved', 'hi' => 'सेव हो गया'],
        'saving'         => ['en' => 'Saving…', 'hi' => 'सेव हो रहा है…'],
        'save_failed'    => ['en' => 'Could not save. Check your internet and try again.', 'hi' => 'सेव नहीं हो पाया। इंटरनेट जाँचें और फिर कोशिश करें।'],
        'next'           => ['en' => 'Save and continue', 'hi' => 'सेव करें और आगे बढ़ें'],
        'back'           => ['en' => 'Back', 'hi' => 'पीछे'],
        'optional'       => ['en' => 'optional', 'hi' => 'वैकल्पिक'],
        'step_of'        => ['en' => 'Step {n} of {total}', 'hi' => 'चरण {n} / {total}'],

        // ---- parts
        'p.details'      => ['en' => 'Business details', 'hi' => 'व्यवसाय की जानकारी'],
        'p.hours'        => ['en' => 'Opening hours', 'hi' => 'खुलने का समय'],
        'p.social'       => ['en' => 'Social media and links', 'hi' => 'सोशल मीडिया और लिंक'],
        'p.logo'         => ['en' => 'Logo', 'hi' => 'लोगो'],
        'p.photos'       => ['en' => 'Photos', 'hi' => 'फ़ोटो'],
        'p.menu'         => ['en' => 'Menu / price list', 'hi' => 'मेन्यू / रेट लिस्ट'],
        'p.extra'        => ['en' => 'About your business', 'hi' => 'आपके व्यवसाय के बारे में'],
        'p.review'       => ['en' => 'Check and send', 'hi' => 'जाँचें और भेजें'],

        // ---- details
        'f.name'         => ['en' => 'Business name', 'hi' => 'व्यवसाय का नाम'],
        'f.tagline'      => ['en' => 'Tagline (one line about your business)', 'hi' => 'टैगलाइन (व्यवसाय के बारे में एक पंक्ति)'],
        'f.phone'        => ['en' => 'Phone number for customers', 'hi' => 'ग्राहकों के लिए फ़ोन नंबर'],
        'f.phone2'       => ['en' => 'Second phone number', 'hi' => 'दूसरा फ़ोन नंबर'],
        'f.whatsapp'     => ['en' => 'WhatsApp number', 'hi' => 'व्हाट्सऐप नंबर'],
        'h.whatsapp'     => ['en' => 'Leave empty if it is the same as the phone number.', 'hi' => 'अगर फ़ोन नंबर वही है तो खाली छोड़ दें।'],
        'f.email'        => ['en' => 'E-mail', 'hi' => 'ई-मेल'],
        'f.address'      => ['en' => 'Full address', 'hi' => 'पूरा पता'],
        'f.city'         => ['en' => 'City / town', 'hi' => 'शहर / कस्बा'],
        'f.pincode'      => ['en' => 'PIN / postal code', 'hi' => 'पिन कोड'],
        'f.map_link'     => ['en' => 'Google Maps link of your place', 'hi' => 'आपकी जगह का Google Maps लिंक'],
        'h.map_link'     => ['en' => 'Open Google Maps → your place → Share → Copy link.', 'hi' => 'Google Maps खोलें → अपनी जगह → Share → Copy link।'],

        // ---- hours
        'hours_intro'    => ['en' => 'Set the time for Monday, then copy it to the other days and change what is different. Open past midnight? Just give the closing time (for example 6:00 PM to 2:00 AM).', 'hi' => 'सोमवार का समय भरें, फिर बाकी दिनों में कॉपी करें और जो अलग हो उसे बदल दें। आधी रात के बाद तक खुला रहता है? बंद होने का समय वैसा ही भरें (जैसे शाम 6:00 से रात 2:00)।'],
        'hours_copy'     => ['en' => 'Copy Monday to all days', 'hi' => 'सोमवार का समय सभी दिनों में कॉपी करें'],
        'hours_open'     => ['en' => 'Opens', 'hi' => 'खुलता है'],
        'hours_close'    => ['en' => 'Closes', 'hi' => 'बंद होता है'],
        'hours_closed'   => ['en' => 'Closed', 'hi' => 'बंद'],
        'f.hours_note'   => ['en' => 'Anything else about timings (lunch break, holidays)', 'hi' => 'समय के बारे में और कुछ (लंच ब्रेक, छुट्टियाँ)'],
        'd.mon'          => ['en' => 'Monday', 'hi' => 'सोमवार'],
        'd.tue'          => ['en' => 'Tuesday', 'hi' => 'मंगलवार'],
        'd.wed'          => ['en' => 'Wednesday', 'hi' => 'बुधवार'],
        'd.thu'          => ['en' => 'Thursday', 'hi' => 'गुरुवार'],
        'd.fri'          => ['en' => 'Friday', 'hi' => 'शुक्रवार'],
        'd.sat'          => ['en' => 'Saturday', 'hi' => 'शनिवार'],
        'd.sun'          => ['en' => 'Sunday', 'hi' => 'रविवार'],

        // ---- social
        'social_intro'   => ['en' => 'Paste the links of your pages. Skip the ones you do not have.', 'hi' => 'अपने पेजों के लिंक पेस्ट करें। जो नहीं हैं उन्हें छोड़ दें।'],
        'f.facebook'     => ['en' => 'Facebook page', 'hi' => 'Facebook पेज'],
        'f.instagram'    => ['en' => 'Instagram', 'hi' => 'Instagram'],
        'f.youtube'      => ['en' => 'YouTube channel', 'hi' => 'YouTube चैनल'],
        'f.google'       => ['en' => 'Google reviews / business profile link', 'hi' => 'Google रिव्यू / बिज़नेस प्रोफ़ाइल लिंक'],
        'f.website'      => ['en' => 'Current website (if any)', 'hi' => 'अभी की वेबसाइट (अगर हो)'],

        // ---- files
        'logo_intro'     => ['en' => 'Your logo as a clear picture (PNG is best). If you have no logo, skip this.', 'hi' => 'आपका लोगो साफ़ तस्वीर में (PNG सबसे अच्छा)। लोगो न हो तो इसे छोड़ दें।'],
        'photos_intro'   => ['en' => 'Up to 20 photos of your place, your work, products or dishes. Clear, bright photos without text on them work best.', 'hi' => 'अपनी जगह, काम, प्रोडक्ट या व्यंजनों की 20 तक फ़ोटो। साफ़, उजली और बिना लिखावट वाली फ़ोटो सबसे अच्छी रहती हैं।'],
        'photos_rights'  => ['en' => 'Please send only photos that are yours to use (taken by you or for you), not photos from Google or other websites.', 'hi' => 'कृपया केवल अपनी फ़ोटो भेजें (आपने या आपके लिए खींची गई), Google या दूसरी वेबसाइटों से ली हुई नहीं।'],
        'menu_intro'     => ['en' => 'Your menu or price list. Best: fill our Excel sheet and upload it — it goes straight into your website. A PDF or a clear photo of the menu also works (we type it in).', 'hi' => 'आपका मेन्यू या रेट लिस्ट। सबसे अच्छा: हमारी Excel शीट भरकर अपलोड करें — वह सीधे आपकी वेबसाइट में चली जाती है। PDF या मेन्यू की साफ़ फ़ोटो भी चलेगी (हम उसे टाइप कर लेंगे)।'],
        'menu_template'  => ['en' => 'Download the Excel sheet', 'hi' => 'Excel शीट डाउनलोड करें'],
        'tpl.menu'       => ['en' => 'Menu (dishes and prices)', 'hi' => 'मेन्यू (व्यंजन और दाम)'],
        'tpl.service'    => ['en' => 'Services and prices', 'hi' => 'सेवाएँ और दाम'],
        'tpl.product'    => ['en' => 'Products and prices', 'hi' => 'प्रोडक्ट और दाम'],
        'tpl.plan'       => ['en' => 'Plans / packages', 'hi' => 'प्लान / पैकेज'],
        'choose_file'    => ['en' => 'Choose file', 'hi' => 'फ़ाइल चुनें'],
        'choose_photos'  => ['en' => 'Add photos', 'hi' => 'फ़ोटो जोड़ें'],
        'file_limits'    => ['en' => 'JPG, PNG or WebP · up to 10 MB each', 'hi' => 'JPG, PNG या WebP · हर फ़ाइल 10 MB तक'],
        'menu_limits'    => ['en' => 'Excel, CSV, PDF or photo · up to 10 MB · at most 3 files', 'hi' => 'Excel, CSV, PDF या फ़ोटो · 10 MB तक · ज़्यादा से ज़्यादा 3 फ़ाइलें'],
        'photos_count'   => ['en' => '{n} of 20 photos', 'hi' => '20 में से {n} फ़ोटो'],
        'uploading'      => ['en' => 'Uploading…', 'hi' => 'अपलोड हो रहा है…'],
        'remove'         => ['en' => 'Remove', 'hi' => 'हटाएँ'],
        'uploaded'       => ['en' => 'Uploaded', 'hi' => 'अपलोड हो गया'],

        // ---- extra (by business type)
        'f.cuisines'      => ['en' => 'What kind of food do you serve?', 'hi' => 'आप किस तरह का खाना परोसते हैं?'],
        'f.food_type'     => ['en' => 'Veg / non-veg', 'hi' => 'शाकाहारी / मांसाहारी'],
        'f.delivery'      => ['en' => 'Do you deliver?', 'hi' => 'क्या आप होम डिलीवरी करते हैं?'],
        'f.delivery_note' => ['en' => 'Delivery area, minimum order, charges', 'hi' => 'डिलीवरी क्षेत्र, न्यूनतम ऑर्डर, शुल्क'],
        'f.services_list' => ['en' => 'Your main services (one per line, with price if you like)', 'hi' => 'आपकी मुख्य सेवाएँ (हर पंक्ति में एक, चाहें तो दाम के साथ)'],
        'f.for_whom'      => ['en' => 'For whom?', 'hi' => 'किसके लिए?'],
        'f.home_service'  => ['en' => 'Do you offer home service?', 'hi' => 'क्या आप घर पर सेवा देते हैं?'],
        'f.doctors'       => ['en' => 'Doctors (one per line: name, degree, speciality, timing)', 'hi' => 'डॉक्टर (हर पंक्ति में एक: नाम, डिग्री, विशेषता, समय)'],
        'f.specialities'  => ['en' => 'Treatments / specialities', 'hi' => 'इलाज / विशेषताएँ'],
        'f.emergency'     => ['en' => 'Emergency service?', 'hi' => 'क्या आपातकालीन सेवा है?'],
        'f.facilities'    => ['en' => 'Facilities (equipment, lockers, parking …)', 'hi' => 'सुविधाएँ (मशीनें, लॉकर, पार्किंग …)'],
        'f.batches'       => ['en' => 'Batches and timings', 'hi' => 'बैच और समय'],
        'f.plans_list'    => ['en' => 'Plans and prices (one per line)', 'hi' => 'प्लान और दाम (हर पंक्ति में एक)'],
        'f.categories'    => ['en' => 'What do you sell? (main categories)', 'hi' => 'आप क्या बेचते हैं? (मुख्य श्रेणियाँ)'],
        'f.brands'        => ['en' => 'Brands you keep', 'hi' => 'आप कौन से ब्रांड रखते हैं'],
        'f.areas'         => ['en' => 'Areas you serve (one per line)', 'hi' => 'आप किन इलाकों में सेवा देते हैं (हर पंक्ति में एक)'],
        'f.support_hours' => ['en' => 'Support timings', 'hi' => 'सपोर्ट का समय'],
        'f.about'         => ['en' => 'About your business (since when, what is special)', 'hi' => 'आपके व्यवसाय के बारे में (कब से है, क्या ख़ास है)'],
        'f.notes'         => ['en' => 'Anything else you want on the website', 'hi' => 'वेबसाइट पर और कुछ जो आप चाहते हैं'],
        'o.'              => ['en' => 'Choose…', 'hi' => 'चुनें…'],
        'o.yes'           => ['en' => 'Yes', 'hi' => 'हाँ'],
        'o.no'            => ['en' => 'No', 'hi' => 'नहीं'],
        'o.veg'           => ['en' => 'Pure veg', 'hi' => 'शुद्ध शाकाहारी'],
        'o.nonveg'        => ['en' => 'Non-veg', 'hi' => 'मांसाहारी'],
        'o.both'          => ['en' => 'Veg and non-veg', 'hi' => 'शाकाहारी और मांसाहारी दोनों'],
        'o.ladies'        => ['en' => 'Ladies', 'hi' => 'महिलाएँ'],
        'o.gents'         => ['en' => 'Gents', 'hi' => 'पुरुष'],
        'o.unisex'        => ['en' => 'Unisex', 'hi' => 'दोनों'],

        // ---- review / submit
        'review_intro'   => ['en' => 'Please check once. After you send, the form is closed — for changes, message us.', 'hi' => 'कृपया एक बार जाँच लें। भेजने के बाद फ़ॉर्म बंद हो जाता है — बदलाव के लिए हमें संदेश भेजें।'],
        'review_missing' => ['en' => 'Still needed:', 'hi' => 'अभी भरना बाकी है:'],
        'review_files'   => ['en' => 'Logo: {logo} · Photos: {photos} · Price list files: {menu}', 'hi' => 'लोगो: {logo} · फ़ोटो: {photos} · रेट लिस्ट फ़ाइलें: {menu}'],
        'submit'         => ['en' => 'Send my details', 'hi' => 'मेरी जानकारी भेजें'],
        'confirm_submit' => ['en' => 'Send now? You cannot change the form after this.', 'hi' => 'अभी भेजें? इसके बाद फ़ॉर्म बदला नहीं जा सकता।'],
        'done_title'     => ['en' => 'Thank you — we have your details', 'hi' => 'धन्यवाद — आपकी जानकारी मिल गई'],
        'done_text'      => ['en' => 'We will start on your website and get back to you. For any change, just message us.', 'hi' => 'हम आपकी वेबसाइट पर काम शुरू करेंगे और आपसे संपर्क करेंगे। कोई बदलाव हो तो हमें संदेश भेजें।'],

        // ---- problems
        'bad_title'      => ['en' => 'This link does not work', 'hi' => 'यह लिंक काम नहीं कर रहा'],
        'bad_text'       => ['en' => 'Please open the link exactly as we sent it, or ask us for a new one.', 'hi' => 'कृपया लिंक ठीक वैसे ही खोलें जैसा हमने भेजा था, या हमसे नया लिंक माँगें।'],
        'expired_title'  => ['en' => 'This link has expired', 'hi' => 'इस लिंक की समय-सीमा खत्म हो गई है'],
        'expired_text'   => ['en' => 'Please ask us for a new link.', 'hi' => 'कृपया हमसे नया लिंक माँगें।'],
        'busy_title'     => ['en' => 'Too many tries', 'hi' => 'बहुत ज़्यादा कोशिशें'],
        'busy_text'      => ['en' => 'Please wait a few minutes and try again.', 'hi' => 'कृपया कुछ मिनट रुककर फिर कोशिश करें।'],
        'e.required'     => ['en' => 'Please fill this in.', 'hi' => 'कृपया इसे भरें।'],
        'e.phone'        => ['en' => 'This does not look like a phone number.', 'hi' => 'यह फ़ोन नंबर जैसा नहीं लग रहा।'],
        'e.email'        => ['en' => 'This does not look like an e-mail address.', 'hi' => 'यह ई-मेल पता जैसा नहीं लग रहा।'],
        'e.url'          => ['en' => 'Please paste a full link (like instagram.com/yourname).', 'hi' => 'कृपया पूरा लिंक पेस्ट करें (जैसे instagram.com/yourname)।'],
        'e.choice'       => ['en' => 'Please choose one of the options.', 'hi' => 'कृपया दिए गए विकल्पों में से एक चुनें।'],
        'e.hours'        => ['en' => 'Give both the opening and the closing time, or mark the day as closed.', 'hi' => 'खुलने और बंद होने दोनों का समय दें, या उस दिन को बंद चुनें।'],
        'e.file_kind'    => ['en' => 'This file cannot be added here.', 'hi' => 'यह फ़ाइल यहाँ नहीं जोड़ी जा सकती।'],
        'e.file_big'     => ['en' => 'This file is larger than 10 MB.', 'hi' => 'यह फ़ाइल 10 MB से बड़ी है।'],
        'e.file_many'    => ['en' => 'The limit of files is reached. Remove one first.', 'hi' => 'फ़ाइलों की सीमा पूरी हो गई। पहले एक हटाएँ।'],
        'e.file_type'    => ['en' => 'This kind of file is not accepted here.', 'hi' => 'इस तरह की फ़ाइल यहाँ नहीं ली जाती।'],
        'e.file_failed'  => ['en' => 'The upload did not work. Please try again.', 'hi' => 'अपलोड नहीं हो पाया। कृपया फिर कोशिश करें।'],
        'e.locked'       => ['en' => 'This form was already sent and is closed.', 'hi' => 'यह फ़ॉर्म पहले ही भेजा जा चुका है और बंद है।'],
        'e.limit'        => ['en' => 'Too many requests. Please wait a few minutes.', 'hi' => 'बहुत ज़्यादा अनुरोध। कृपया कुछ मिनट रुकें।'],
        'e.session'      => ['en' => 'Please reload the page and try again.', 'hi' => 'कृपया पेज दोबारा खोलें और फिर कोशिश करें।'],
    ];
}

function t(string $key, array $vars = []): string
{
    return Lang::t($key, $vars);
}
