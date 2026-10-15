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

    /**
     * Formal template sets, chosen by the business type of a prospect's blueprint (see SETS):
     *   hospital    hospitals — formal
     *   education   schools and colleges — formal, with the line about fee / attendance / admission software
     *   playschool  play schools — friendly and respectful
     * English and Odia; a prospect set to Hindi gets the English text. No "offer" message.
     */
    public const FORMAL_KINDS = ['short' => 'Short', 'detailed' => 'Detailed', 'day3' => 'Day 3 follow-up', 'day7' => 'Day 7 follow-up'];
    public const FORMAL_LANGUAGES = ['en', 'or'];
    public const FORMAL_SETS = ['hospital' => 'Hospitals', 'education' => 'Schools and colleges', 'playschool' => 'Play schools'];
    /** business type of the blueprint => template set */
    public const SET_FOR_TYPE = ['hospital' => 'hospital', 'school' => 'education', 'college' => 'education', 'playschool' => 'playschool'];

    /** @return array<string, array<string, array<string, string>>> set => language => kind => text */
    public static function formalDefaults(): array
    {
        return [
            'hospital' => [
                'en' => [
                    'short' => "Good day. My name is {my_name}; I build websites for hospitals and clinics. I have prepared a sample website for {business}[[, {city}]] — with emergency numbers, departments, doctors’ OPD timings and directions:\n{demo_link}\n\nIf it is of interest, I would be glad to show it to your administration.[[ Starting from {price}.]]\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "Good day. My name is {my_name}; I build websites for hospitals and clinics.\n\nI have prepared a sample website for {business}[[, {city}]]:\n{demo_link}\n\nIt shows:\n• Emergency and ambulance numbers at the top, one tap to call\n• Departments and consultants with their OPD days and timings\n• Appointment requests on WhatsApp\n• Facilities, visiting hours and directions on Google Maps\n\nThe names, numbers and photographs in it are samples; everything is replaced with the hospital’s own, approved by you before it goes online.[[ Starting from {price}.]]\n\nMay I show it to the person who looks after this at {business}?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "Good day. This is {my_name}, writing again about the sample website for {business}. [[{if_seen}Thank you for taking a look at it.]][[{if_unseen}Perhaps you have not had the time to open it yet:]]\n{demo_link}\n\nIf you would like departments, doctors or timings changed in it, please tell me — I can show it with the hospital’s own details.\n— {my_name}[[, {my_phone}]]",
                    'day7' => "Good day. This is {my_name}. I am writing one last time about the sample website for {business}:\n{demo_link}\n\nThe sample remains online for a few more days.[[ Starting from {price}.]] If the hospital would like to go ahead, please reply and I will call at a time that suits you.\n— {my_name}[[, {my_phone}]]",
                ],
                'or' => [
                    'short' => "ନମସ୍କାର। ମୋ ନାମ {my_name}; ମୁଁ ହସ୍ପିଟାଲ୍ ଓ କ୍ଲିନିକ୍ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ। {business}[[, {city}]] ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ କରିଛି — ଜରୁରୀକାଳୀନ ନମ୍ବର, ବିଭାଗ, ଡାକ୍ତରଙ୍କ OPD ସମୟ ଓ ରାସ୍ତା ସହ:\n{demo_link}\n\nଆଗ୍ରହ ଥିଲେ ମୁଁ ଏହାକୁ ଆପଣଙ୍କ ପ୍ରଶାସନକୁ ଦେଖାଇବାକୁ ପ୍ରସ୍ତୁତ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "ନମସ୍କାର। ମୋ ନାମ {my_name}; ମୁଁ ହସ୍ପିଟାଲ୍ ଓ କ୍ଲିନିକ୍ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ।\n\n{business}[[, {city}]] ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ କରିଛି:\n{demo_link}\n\nଏଥିରେ ଅଛି:\n• ଉପରେ ଜରୁରୀକାଳୀନ ଓ ଆମ୍ବୁଲାନ୍ସ ନମ୍ବର, ଗୋଟିଏ ଟ୍ୟାପ୍‌ରେ କଲ୍\n• ବିଭାଗ ଓ ଡାକ୍ତରଙ୍କ OPD ଦିନ ଓ ସମୟ\n• WhatsApp ରେ ଆପଏଣ୍ଟମେଣ୍ଟ ଅନୁରୋଧ\n• ସୁବିଧା, ସାକ୍ଷାତ ସମୟ ଓ Google Maps ରେ ରାସ୍ତା\n\nଏଥିରେ ଥିବା ନାମ, ନମ୍ବର ଓ ଫଟୋ ନମୁନା ମାତ୍ର; ଅନଲାଇନ୍ ହେବା ପୂର୍ବରୁ ସବୁକିଛି ହସ୍ପିଟାଲ୍‌ର ନିଜ ତଥ୍ୟରେ ବଦଳାଯିବ ଓ ଆପଣଙ୍କ ଅନୁମୋଦନ ନିଆଯିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n\n{business} ରେ ଏହି ବିଷୟ ଦେଖୁଥିବା ବ୍ୟକ୍ତିଙ୍କୁ ମୁଁ ଏହା ଦେଖାଇପାରିବି କି?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "ନମସ୍କାର। ମୁଁ {my_name}, {business} ର ନମୁନା ୱେବସାଇଟ୍ ବିଷୟରେ ପୁଣି ଥରେ ଲେଖୁଛି। [[{if_seen}ଏହାକୁ ଦେଖିଥିବାରୁ ଧନ୍ୟବାଦ।]][[{if_unseen}ହୁଏତ ଏହାକୁ ଖୋଲିବାକୁ ସମୟ ମିଳିନାହିଁ:]]\n{demo_link}\n\nଏଥିରେ ବିଭାଗ, ଡାକ୍ତର କିମ୍ବା ସମୟ ବଦଳାଇବାକୁ ଚାହିଁଲେ ଦୟାକରି କହନ୍ତୁ — ମୁଁ ଏହାକୁ ହସ୍ପିଟାଲ୍‌ର ନିଜ ତଥ୍ୟ ସହ ଦେଖାଇପାରିବି।\n— {my_name}[[, {my_phone}]]",
                    'day7' => "ନମସ୍କାର। ମୁଁ {my_name}। {business} ର ନମୁନା ୱେବସାଇଟ୍ ବିଷୟରେ ଶେଷ ଥର ଲେଖୁଛି:\n{demo_link}\n\nଏହି ନମୁନା ଆଉ କିଛି ଦିନ ଅନଲାଇନ୍ ରହିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]] ହସ୍ପିଟାଲ୍ ଆଗକୁ ବଢ଼ିବାକୁ ଚାହିଁଲେ ଦୟାକରି ଉତ୍ତର ଦିଅନ୍ତୁ, ଆପଣଙ୍କ ସୁବିଧା ଅନୁସାରେ ମୁଁ କଲ୍ କରିବି।\n— {my_name}[[, {my_phone}]]",
                ],
            ],
            'education' => [
                'en' => [
                    'short' => "Good day. My name is {my_name}; I build websites for schools and colleges. I have prepared a sample website for {business}[[, {city}]] — with admissions, classes or courses, facilities, a notice board and directions:\n{demo_link}\n\nFee, attendance and admission software is also available.[[ Starting from {price}.]]\nIf it is of interest, I would be glad to show it to your management.\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "Good day. My name is {my_name}; I build websites for schools and colleges.\n\nI have prepared a sample website for {business}[[, {city}]]:\n{demo_link}\n\nIt shows:\n• Admissions open, with an enquiry button on WhatsApp\n• Classes or courses, facilities and the admission process\n• A notice board for announcements and documents\n• Timings and directions on Google Maps\n\nFee, attendance and admission software is also available.\n\nThe names, figures and photographs in it are samples; everything is replaced with the institution’s own, approved by you before it goes online.[[ Starting from {price}.]]\n\nMay I show it to the person who looks after this at {business}?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "Good day. This is {my_name}, writing again about the sample website for {business}. [[{if_seen}Thank you for taking a look at it.]][[{if_unseen}Perhaps you have not had the time to open it yet:]]\n{demo_link}\n\nIf you would like classes, courses or the notice board changed in it, please tell me — I can show it with your own details. Fee, attendance and admission software is also available.\n— {my_name}[[, {my_phone}]]",
                    'day7' => "Good day. This is {my_name}. I am writing one last time about the sample website for {business}:\n{demo_link}\n\nThe sample remains online for a few more days.[[ Starting from {price}.]] If you would like to go ahead, please reply and I will call at a time that suits you.\n— {my_name}[[, {my_phone}]]",
                ],
                'or' => [
                    'short' => "ନମସ୍କାର। ମୋ ନାମ {my_name}; ମୁଁ ସ୍କୁଲ ଓ କଲେଜ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ। {business}[[, {city}]] ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ କରିଛି — ଆଡମିସନ, ଶ୍ରେଣୀ ବା ପାଠ୍ୟକ୍ରମ, ସୁବିଧା, ନୋଟିସ ବୋର୍ଡ ଓ ରାସ୍ତା ସହ:\n{demo_link}\n\nଫି, ଉପସ୍ଥାନ ଓ ଆଡମିସନ ସଫ୍ଟୱେର୍ ମଧ୍ୟ ଉପଲବ୍ଧ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\nଆଗ୍ରହ ଥିଲେ ମୁଁ ଏହାକୁ ଆପଣଙ୍କ ପରିଚାଳନା କମିଟିକୁ ଦେଖାଇବାକୁ ପ୍ରସ୍ତୁତ।\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "ନମସ୍କାର। ମୋ ନାମ {my_name}; ମୁଁ ସ୍କୁଲ ଓ କଲେଜ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ।\n\n{business}[[, {city}]] ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ କରିଛି:\n{demo_link}\n\nଏଥିରେ ଅଛି:\n• ଆଡମିସନ ଖୋଲା, WhatsApp ରେ ପଚରାଉଚରା ବଟନ୍ ସହ\n• ଶ୍ରେଣୀ ବା ପାଠ୍ୟକ୍ରମ, ସୁବିଧା ଓ ଆଡମିସନ ପ୍ରକ୍ରିୟା\n• ଘୋଷଣା ଓ ଦଲିଲ ପାଇଁ ନୋଟିସ ବୋର୍ଡ\n• ସମୟ ଓ Google Maps ରେ ରାସ୍ତା\n\nଫି, ଉପସ୍ଥାନ ଓ ଆଡମିସନ ସଫ୍ଟୱେର୍ ମଧ୍ୟ ଉପଲବ୍ଧ।\n\nଏଥିରେ ଥିବା ନାମ, ସଂଖ୍ୟା ଓ ଫଟୋ ନମୁନା ମାତ୍ର; ଅନଲାଇନ୍ ହେବା ପୂର୍ବରୁ ସବୁକିଛି ଆପଣଙ୍କ ପ୍ରତିଷ୍ଠାନର ନିଜ ତଥ୍ୟରେ ବଦଳାଯିବ ଓ ଆପଣଙ୍କ ଅନୁମୋଦନ ନିଆଯିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n\n{business} ରେ ଏହି ବିଷୟ ଦେଖୁଥିବା ବ୍ୟକ୍ତିଙ୍କୁ ମୁଁ ଏହା ଦେଖାଇପାରିବି କି?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "ନମସ୍କାର। ମୁଁ {my_name}, {business} ର ନମୁନା ୱେବସାଇଟ୍ ବିଷୟରେ ପୁଣି ଥରେ ଲେଖୁଛି। [[{if_seen}ଏହାକୁ ଦେଖିଥିବାରୁ ଧନ୍ୟବାଦ।]][[{if_unseen}ହୁଏତ ଏହାକୁ ଖୋଲିବାକୁ ସମୟ ମିଳିନାହିଁ:]]\n{demo_link}\n\nଏଥିରେ ଶ୍ରେଣୀ, ପାଠ୍ୟକ୍ରମ କିମ୍ବା ନୋଟିସ ବୋର୍ଡ ବଦଳାଇବାକୁ ଚାହିଁଲେ ଦୟାକରି କହନ୍ତୁ — ମୁଁ ଏହାକୁ ଆପଣଙ୍କ ନିଜ ତଥ୍ୟ ସହ ଦେଖାଇପାରିବି। ଫି, ଉପସ୍ଥାନ ଓ ଆଡମିସନ ସଫ୍ଟୱେର୍ ମଧ୍ୟ ଉପଲବ୍ଧ।\n— {my_name}[[, {my_phone}]]",
                    'day7' => "ନମସ୍କାର। ମୁଁ {my_name}। {business} ର ନମୁନା ୱେବସାଇଟ୍ ବିଷୟରେ ଶେଷ ଥର ଲେଖୁଛି:\n{demo_link}\n\nଏହି ନମୁନା ଆଉ କିଛି ଦିନ ଅନଲାଇନ୍ ରହିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]] ଆଗକୁ ବଢ଼ିବାକୁ ଚାହିଁଲେ ଦୟାକରି ଉତ୍ତର ଦିଅନ୍ତୁ, ଆପଣଙ୍କ ସୁବିଧା ଅନୁସାରେ ମୁଁ କଲ୍ କରିବି।\n— {my_name}[[, {my_phone}]]",
                ],
            ],
            'playschool' => [
                'en' => [
                    'short' => "Namaste! I am {my_name}; I make websites for play schools. I have made a sample website for {business}[[, {city}]] — with your programmes, what keeps the children safe, photos and an admission enquiry button on WhatsApp:\n{demo_link}\n\nDo have a look — I would be happy to make it yours.[[ Starting from {price}.]]\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "Namaste! I am {my_name}; I make websites for play schools.\n\nHere is a sample website I made for {business}[[, {city}]]:\n{demo_link}\n\nParents can see:\n• Admissions open, with an enquiry button on WhatsApp\n• Playgroup, Nursery, LKG, UKG and Day care — age and timings\n• What keeps the children safe: CCTV, trained staff, transport, healthy snacks\n• A day at school, photos, timings and directions\n\nThe names, fees and photographs in it are samples — with your own details and photos it becomes your school’s website.[[ Starting from {price}.]]\n\nWould you like to see it with your details?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "Namaste! {my_name} here again, about the sample website for {business}. [[{if_seen}Thank you for having a look!]][[{if_unseen}Whenever you have a minute, here it is:]]\n{demo_link}\n\nIf you would like the programmes, fees or photos changed, just tell me — I will show it with your own details.\n— {my_name}[[, {my_phone}]]",
                    'day7' => "Namaste! {my_name} here. This is my last message about the website for {business}:\n{demo_link}\n\nThe sample stays online for a few more days.[[ Starting from {price}.]] If you would like it for the coming admissions, just reply and I will call you.\n— {my_name}[[, {my_phone}]]",
                ],
                'or' => [
                    'short' => "ନମସ୍କାର! ମୁଁ {my_name}; ପ୍ଲେ ସ୍କୁଲ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ। {business}[[, {city}]] ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ତିଆରି କରିଛି — ଆପଣଙ୍କ କାର୍ଯ୍ୟକ୍ରମ, ପିଲାଙ୍କ ସୁରକ୍ଷା, ଫଟୋ ଓ WhatsApp ରେ ଆଡମିସନ ପଚରାଉଚରା ବଟନ୍ ସହ:\n{demo_link}\n\nଥରେ ଦେଖନ୍ତୁ — ଏହାକୁ ଆପଣଙ୍କ ନିଜ ୱେବସାଇଟ୍ କରିବାକୁ ମୁଁ ଖୁସି ହେବି।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n— {my_name}[[, {my_phone}]]",
                    'detailed' => "ନମସ୍କାର! ମୁଁ {my_name}; ପ୍ଲେ ସ୍କୁଲ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ।\n\n{business}[[, {city}]] ପାଇଁ ତିଆରି ନମୁନା ୱେବସାଇଟ୍:\n{demo_link}\n\nଅଭିଭାବକମାନେ ଦେଖିପାରିବେ:\n• ଆଡମିସନ ଖୋଲା, WhatsApp ରେ ପଚରାଉଚରା ବଟନ୍ ସହ\n• ପ୍ଲେଗ୍ରୁପ୍, ନର୍ସରୀ, LKG, UKG ଓ ଡେ କେୟାର — ବୟସ ଓ ସମୟ\n• ପିଲାଙ୍କ ସୁରକ୍ଷା: CCTV, ତାଲିମପ୍ରାପ୍ତ କର୍ମଚାରୀ, ଯାତାୟାତ, ପୁଷ୍ଟିକର ଜଳଖିଆ\n• ସ୍କୁଲରେ ଗୋଟିଏ ଦିନ, ଫଟୋ, ସମୟ ଓ ରାସ୍ତା\n\nଏଥିରେ ଥିବା ନାମ, ଫି ଓ ଫଟୋ ନମୁନା ମାତ୍ର — ଆପଣଙ୍କ ନିଜ ତଥ୍ୟ ଓ ଫଟୋ ସହ ଏହା ଆପଣଙ୍କ ସ୍କୁଲର ୱେବସାଇଟ୍ ହେବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n\nଆପଣଙ୍କ ତଥ୍ୟ ସହ ଦେଖିବାକୁ ଚାହିଁବେ କି?\n— {my_name}[[, {my_phone}]]",
                    'day3' => "ନମସ୍କାର! ମୁଁ {my_name}, {business} ର ନମୁନା ୱେବସାଇଟ୍ ବିଷୟରେ ପୁଣି ଥରେ ଲେଖୁଛି। [[{if_seen}ଦେଖିଥିବାରୁ ଧନ୍ୟବାଦ!]][[{if_unseen}ସମୟ ମିଳିଲେ ଥରେ ଦେଖନ୍ତୁ:]]\n{demo_link}\n\nକାର୍ଯ୍ୟକ୍ରମ, ଫି କିମ୍ବା ଫଟୋ ବଦଳାଇବାକୁ ଚାହିଁଲେ କହନ୍ତୁ — ମୁଁ ଆପଣଙ୍କ ନିଜ ତଥ୍ୟ ସହ ଦେଖାଇବି।\n— {my_name}[[, {my_phone}]]",
                    'day7' => "ନମସ୍କାର! ମୁଁ {my_name}। {business} ର ୱେବସାଇଟ୍ ବିଷୟରେ ଏହା ମୋର ଶେଷ ମେସେଜ୍:\n{demo_link}\n\nଏହି ନମୁନା ଆଉ କିଛି ଦିନ ଅନଲାଇନ୍ ରହିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]] ଆସନ୍ତା ଆଡମିସନ ପାଇଁ ଚାହିଁଲେ ଉତ୍ତର ଦିଅନ୍ତୁ, ମୁଁ କଲ୍ କରିବି।\n— {my_name}[[, {my_phone}]]",
                ],
            ],
        ];
    }
    /**
     * A price text → the amount alone: "₹999 se shuru", "starting from ₹999", "₹999 onwards" → "₹999".
     * The words belong to the templates ("Starting from {price}"), in the language of the message.
     */
    public static function amountOnly(mixed $text): string
    {
        $t = (string) preg_replace('/\b(se\s+shuru(\s+hai)?|starting\s+(from|at)|starts?\s+(from|at)|from|onwards?|only)\b/iu', ' ', is_string($text) ? $text : '');
        $t = str_replace(['से शुरू', 'शुरुआती कीमत', 'सिर्फ़', 'ଆରମ୍ଭ ମୂଲ୍ୟ', 'ଠାରୁ ଆରମ୍ଭ', 'ମାତ୍ର'], ' ', $t);
        $t = (string) preg_replace('/\s+/u', ' ', $t);
        return (string) preg_replace('/^[\s\-–—:,.;]+|[\s\-–—:,.;\/]+$/u', '', $t); // not trim(): its list is bytes, and ₹ is three of them
    }

    /** The formal template set of a prospect (hospital / education / playschool), null for the normal templates. Decided by its blueprint's business type. */
    public static function formalSet(array $p): ?string
    {
        static $types = [];
        $key = (string) ($p['blueprint_key'] ?? '');
        if ($key === '') {
            return null;
        }
        $types[$key] ??= (string) (BlueprintRepository::find($key)['business_type'] ?? '');
        return self::SET_FOR_TYPE[$types[$key]] ?? null;
    }

    public static function isFormal(array $p): bool
    {
        return self::formalSet($p) !== null;
    }

    /** The kinds offered in a pitch box for this prospect (hospitals get no "offer"). */
    public static function stylesFor(array $p): array
    {
        return self::isFormal($p) ? array_intersect_key(self::STYLES, self::FORMAL_KINDS) : self::STYLES;
    }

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
                'day7' => "Hello! This is {my_name}. I am writing one last time about the website for {business}:\n{demo_link}\n\nThe sample stays online for a few more days. If you want it[[ (starting from {price})]], reply YES and I will call you.",
                'welcome' => "Hello! Thank you for choosing us for the website of {business}.\n\nTo make it yours, please fill in this short form — your details, timings, logo and photos (about 10 minutes, on your phone):\n{onboarding_link}\n\nAs soon as it is in, I will show you the finished website.\n— {my_name}[[, {my_phone}]]",
            ],
            'hi' => [
                'day3' => "नमस्ते! मैं {my_name}, फिर से लिख रहा हूँ। [[{if_seen}{business} के लिए बनाई सैंपल वेबसाइट देखने के लिए धन्यवाद।]][[{if_unseen}क्या आपको {business} के लिए बनाई सैंपल वेबसाइट देखने का समय मिला?]]\n{demo_link}\n\nइसमें कोई बदलाव चाहिए तो बताइए — मैं इसे आपकी अपनी फ़ोटो के साथ दिखा सकता हूँ।",
                'day7' => "नमस्ते! मैं {my_name}। {business} की वेबसाइट के बारे में आख़िरी बार मैसेज कर रहा हूँ:\n{demo_link}\n\nयह सैंपल कुछ दिन और ऑनलाइन रहेगा। अगर आपको यह चाहिए[[ (शुरुआती कीमत {price})]], तो YES लिखकर भेजिए, मैं कॉल करूँगा।",
                'welcome' => "नमस्ते! {business} की वेबसाइट के लिए हमें चुनने का धन्यवाद।\n\nइसे पूरी तरह आपका बनाने के लिए कृपया यह छोटा फ़ॉर्म भर दीजिए — आपकी जानकारी, समय, लोगो और फ़ोटो (फ़ोन पर लगभग 10 मिनट):\n{onboarding_link}\n\nजानकारी मिलते ही मैं आपको तैयार वेबसाइट दिखाऊँगा।\n— {my_name}[[, {my_phone}]]",
            ],
            'or' => [
                'day3' => "ନମସ୍କାର! ମୁଁ {my_name}, ପୁଣି ଥରେ ମେସେଜ୍ କରୁଛି। [[{if_seen}{business} ପାଇଁ ତିଆରି ନମୁନା ୱେବସାଇଟ୍ ଦେଖିଥିବାରୁ ଧନ୍ୟବାଦ।]][[{if_unseen}{business} ପାଇଁ ତିଆରି ନମୁନା ୱେବସାଇଟ୍ ଦେଖିବାକୁ ସମୟ ପାଇଲେ କି?]]\n{demo_link}\n\nଏଥିରେ କିଛି ବଦଳାଇବାକୁ ଚାହିଁଲେ କହନ୍ତୁ — ମୁଁ ଏହାକୁ ଆପଣଙ୍କ ନିଜ ଫଟୋ ସହ ଦେଖାଇପାରିବି।",
                'day7' => "ନମସ୍କାର! ମୁଁ {my_name}। {business} ର ୱେବସାଇଟ୍ ବିଷୟରେ ଶେଷ ଥର ମେସେଜ୍ କରୁଛି:\n{demo_link}\n\nଏହି ନମୁନା ଆଉ କିଛି ଦିନ ଅନଲାଇନ୍ ରହିବ। ଯଦି ଆପଣ ଏହା ଚାହାଁନ୍ତି[[ (ଆରମ୍ଭ ମୂଲ୍ୟ {price})]], YES ଲେଖି ପଠାନ୍ତୁ, ମୁଁ କଲ୍ କରିବି।",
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
            // The amount only ("₹4,999", "SAR 499"): the templates say "Starting from {price}" in their own language.
            // A price for prospects of one blueprint; when set it is used instead of the region's price.
            'price_blueprint' => ['file:hospital' => '₹4,999', 'file:playschool' => '₹2,999', 'file:school' => '₹4,999', 'file:college' => '₹6,999'],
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
                    'detailed' => "Hello! I am {my_name}. I build websites for small businesses.\n\nI saw that {business}[[ in {city}]] does not have its own website[[, although it has a {rating}★ rating on Google with {reviews} reviews]]. So I made a sample for you:\n{demo_link}\n\nYour name, phone number, address and directions are already in it. With your own photos and timings it can be live in 2–3 days.[[ Starting from {price}.]]\n\nMay I show you how it would look with your details?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "Hello! A sample website for {business} is ready:\n{demo_link}\n\nThis week: your own website with your photos, a WhatsApp button and Google Maps directions[[ (starting from {price})]] — live in 3 days.\n\nReply YES and I will call you.\n— {my_name}[[, {my_phone}]]",
                ],
                'hi' => [
                    'short' => "नमस्ते! मैं {my_name} हूँ। मैंने {business} के लिए एक सैंपल वेबसाइट बनाई है:\n{demo_link}\n\n[[Google पर आपकी {rating}★ रेटिंग ({reviews} रिव्यू) है — इसके साथ एक अच्छी वेबसाइट भी होनी चाहिए। ]]एक बार देख लीजिए — पसंद आए तो आपकी अपनी फ़ोटो और जानकारी के साथ इसे चालू कर दूँगा।",
                    'detailed' => "नमस्ते! मैं {my_name} हूँ। मैं छोटे व्यवसायों के लिए वेबसाइट बनाता हूँ।\n\nमैंने देखा कि[[ {city} के]] {business} की अपनी वेबसाइट नहीं है[[, जबकि Google पर आपकी {rating}★ रेटिंग और {reviews} रिव्यू हैं]]। इसलिए मैंने आपके लिए एक सैंपल बनाया है:\n{demo_link}\n\nइसमें आपका नाम, फ़ोन नंबर, पता और रास्ता (Directions) पहले से है। आपकी अपनी फ़ोटो और समय डालकर यह 2–3 दिन में चालू हो सकती है।[[ शुरुआती कीमत {price} है।]]\n\nक्या मैं दिखाऊँ कि आपकी जानकारी के साथ यह कैसी दिखेगी?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "नमस्ते! {business} के लिए एक सैंपल वेबसाइट तैयार है:\n{demo_link}\n\nइस हफ़्ते का ऑफ़र: आपकी फ़ोटो, WhatsApp बटन और Google Maps रास्ते के साथ आपकी अपनी वेबसाइट[[ (शुरुआती कीमत {price})]] — 3 दिन में चालू।\n\nYES लिखकर भेजिए, मैं आपको कॉल करूँगा।\n— {my_name}[[, {my_phone}]]",
                ],
                'or' => [
                    'short' => "ନମସ୍କାର! ମୁଁ {my_name}। ମୁଁ {business} ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ତିଆରି କରିଛି:\n{demo_link}\n\n[[Google ରେ ଆପଣଙ୍କର {rating}★ ରେଟିଂ ({reviews} ରିଭ୍ୟୁ) ଅଛି — ଏହା ସହ ଏକ ଭଲ ୱେବସାଇଟ୍ ମଧ୍ୟ ରହିବା ଉଚିତ। ]]ଥରେ ଦେଖନ୍ତୁ — ପସନ୍ଦ ହେଲେ ଆପଣଙ୍କ ନିଜ ଫଟୋ ଓ ତଥ୍ୟ ସହ ଏହାକୁ ଚାଲୁ କରିଦେବି।",
                    'detailed' => "ନମସ୍କାର! ମୁଁ {my_name}। ମୁଁ ଛୋଟ ବ୍ୟବସାୟ ପାଇଁ ୱେବସାଇଟ୍ ତିଆରି କରେ।\n\nମୁଁ ଦେଖିଲି[[ {city} ର]] {business} ର ନିଜର ୱେବସାଇଟ୍ ନାହିଁ[[, ଯଦିଓ Google ରେ ଆପଣଙ୍କର {rating}★ ରେଟିଂ ଓ {reviews} ରିଭ୍ୟୁ ଅଛି]]। ତେଣୁ ମୁଁ ଆପଣଙ୍କ ପାଇଁ ଏକ ନମୁନା ତିଆରି କରିଛି:\n{demo_link}\n\nଏଥିରେ ଆପଣଙ୍କ ନାମ, ଫୋନ୍ ନମ୍ବର, ଠିକଣା ଓ ରାସ୍ତା (Directions) ଆଗରୁ ଅଛି। ଆପଣଙ୍କ ନିଜ ଫଟୋ ଓ ସମୟ ଦେଲେ ଏହା 2–3 ଦିନରେ ଚାଲୁ ହୋଇପାରିବ।[[ ଆରମ୍ଭ ମୂଲ୍ୟ {price}।]]\n\nଆପଣଙ୍କ ତଥ୍ୟ ସହ ଏହା କିପରି ଦେଖାଯିବ, ମୁଁ ଦେଖାଇବି କି?\n— {my_name}[[, {my_phone}]]",
                    'offer' => "ନମସ୍କାର! {business} ପାଇଁ ଏକ ନମୁନା ୱେବସାଇଟ୍ ପ୍ରସ୍ତୁତ:\n{demo_link}\n\nଏହି ସପ୍ତାହର ଅଫର୍: ଆପଣଙ୍କ ଫଟୋ, WhatsApp ବଟନ୍ ଓ Google Maps ରାସ୍ତା ସହ ଆପଣଙ୍କ ନିଜ ୱେବସାଇଟ୍[[ (ଆରମ୍ଭ ମୂଲ୍ୟ {price})]] — 3 ଦିନରେ ଚାଲୁ।\n\nYES ଲେଖି ପଠାନ୍ତୁ, ମୁଁ ଆପଣଙ୍କୁ କଲ୍ କରିବି।\n— {my_name}[[, {my_phone}]]",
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
        // As saved (an emptied price stays empty) — plus the default of a blueprint that was added after the last save.
        $known = is_array($saved['price_blueprint_known'] ?? null) ? $saved['price_blueprint_known'] : (is_array($saved['price_blueprint'] ?? null) ? ['file:hospital'] : []);
        $s['price_blueprint'] = is_array($saved['price_blueprint'] ?? null) ? array_map('strval', $saved['price_blueprint']) + array_diff_key($d['price_blueprint'], array_flip($known)) : $d['price_blueprint'];
        $s['price'] = array_map([self::class, 'amountOnly'], $s['price']); // an older "₹999 se shuru" is read as "₹999"
        $s['price_blueprint'] = array_filter(array_map([self::class, 'amountOnly'], $s['price_blueprint']), fn ($v) => $v !== '');
        $s['formal'] = self::formalDefaults();
        $own = is_array($saved['formal'] ?? null) ? $saved['formal'] : [];
        if (isset($own['en']) || isset($own['or'])) { // saved before there were sets: those were the hospital texts
            $own = ['hospital' => $own];
        }
        foreach ($s['formal'] as $setKey => $langs) {
            foreach ($langs as $lang => $kinds) {
                foreach ($kinds as $kind => $text) {
                    $mine = $own[$setKey][$lang][$kind] ?? '';
                    $s['formal'][$setKey][$lang][$kind] = is_string($mine) && trim($mine) !== '' ? $mine : $text;
                }
            }
        }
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
            'price' => trim((string) ($s['price_blueprint'][(string) ($p['blueprint_key'] ?? '')] ?? '')) ?: trim((string) ($s['price'][$p['country'] === 'SA' ? 'SA' : 'IN'] ?? '')),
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
        if ($style !== 'welcome' && ($set = self::formalSet($p)) !== null) { // hospital, school, play school: its own wording, English for Hindi, no offer
            $formalLang = in_array($lang, self::FORMAL_LANGUAGES, true) ? $lang : 'en';
            $template = (string) $s['formal'][$set][$formalLang][isset(self::FORMAL_KINDS[$style]) ? $style : 'detailed'];
            $lang = $formalLang; // the opt-out line in the same language
        } else {
            $template = (string) $s['templates'][$lang][$style];
        }
        $text = self::fill($template, self::values($p, $s));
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
