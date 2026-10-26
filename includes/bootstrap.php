<?php
declare(strict_types=1);

// Single entry point for every admin page: config, error mode, libraries, session.

define('APP_ROOT', dirname(__DIR__));

if (!is_file(APP_ROOT . '/config.php')) {
    http_response_code(500);
    exit('config.php not found. Copy config.sample.php to config.php and set your DB details.');
}
require APP_ROOT . '/config.php';

date_default_timezone_set(APP_TIMEZONE);
error_reporting(E_ALL);
ini_set('display_errors', APP_ENV === 'local' ? '1' : '0');

if (!is_file(APP_ROOT . '/vendor/autoload.php')) {
    http_response_code(500);
    exit('vendor/ not found. Run "composer install" in the project folder.');
}
require APP_ROOT . '/vendor/autoload.php'; // Twig, HTMLPurifier, Engine\ classes

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/csrf.php';
require __DIR__ . '/validator.php';
require __DIR__ . '/options.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/ui.php';
require __DIR__ . '/ClientRepository.php';
require __DIR__ . '/SiteRepository.php';
require __DIR__ . '/PageRepository.php';
require __DIR__ . '/SectionRepository.php';
require __DIR__ . '/ThemePresetRepository.php';
require __DIR__ . '/MediaRepository.php';
require __DIR__ . '/MediaUsage.php';
require __DIR__ . '/ItemCategoryRepository.php';
require __DIR__ . '/ItemRepository.php';
require __DIR__ . '/ItemForm.php';
require __DIR__ . '/ItemCsv.php';
require __DIR__ . '/VersionRepository.php';
require __DIR__ . '/ExportRepository.php';
require __DIR__ . '/RedirectRepository.php';
require __DIR__ . '/SeoRepository.php';
require __DIR__ . '/PublishChecklist.php';
require __DIR__ . '/Backup.php';
require __DIR__ . '/Blueprint.php';
require __DIR__ . '/BlueprintRepository.php';
require __DIR__ . '/SiteDuplicator.php';
require __DIR__ . '/BlockRepository.php';
require __DIR__ . '/GlobalBlockRepository.php';
require __DIR__ . '/SectionCopier.php';
require __DIR__ . '/Onboarding.php';
require __DIR__ . '/OnboardingSync.php';
require __DIR__ . '/AppSettings.php';
require __DIR__ . '/ProspectRules.php';
require __DIR__ . '/ProspectRepository.php';
require __DIR__ . '/ProspectImport.php';
require __DIR__ . '/ProspectDemo.php';
require __DIR__ . '/Pitch.php';
require __DIR__ . '/ProspectViews.php';
require __DIR__ . '/ProspectFollowups.php';
require __DIR__ . '/ProspectConvert.php';
require __DIR__ . '/ProspectPhotos.php';
require __DIR__ . '/Places.php';
require __DIR__ . '/ProspectGoogle.php';
require __DIR__ . '/WebsiteCheck.php';
require __DIR__ . '/Showcase.php';
require __DIR__ . '/SiteDocuments.php';
require __DIR__ . '/SiteStyle.php';
require __DIR__ . '/SamplePeople.php';
require __DIR__ . '/StylePlan.php';
require __DIR__ . '/CategoryLook.php';
require __DIR__ . '/BlueprintLayout.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

start_secure_session();
