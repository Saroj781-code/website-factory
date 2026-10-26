<?php
declare(strict_types=1);

/** Fixed option lists shared by forms, validation and (later) the engine. */
final class Options
{
    public const BUSINESS_TYPES = [
        'restaurant' => 'Restaurant / Cafe',
        'salon'      => 'Salon / Spa',
        'clinic'     => 'Clinic / Doctor',
        'hospital'   => 'Hospital',
        'playschool' => 'Play School',
        'school'     => 'School',
        'college'    => 'College / Institute',
        'gym'        => 'Gym / Fitness',
        'automobile' => 'Automobile',
        'isp'        => 'Internet Provider (ISP)',
        'shop'       => 'Shop / Retail',
        'realestate' => 'Real Estate',
        'agency'     => 'Agency / Services',
        'services'   => 'Local services (plumber, electrician, repair)',
    ];

    public const WEBSITE_TYPES = [
        'single'    => 'Single Page',
        'multi'     => 'Multi Page',
        'landing'   => 'Landing Page',
        'catalogue' => 'Catalogue',
        'portfolio' => 'Portfolio',
        'blog'      => 'Blog',
    ];

    public const PACKAGES = [
        'basic'    => 'Basic',
        'standard' => 'Standard',
        'premium'  => 'Premium',
    ];

    public const SITE_STATUSES = [
        'draft'     => 'Draft',
        'demo'      => 'Demo',
        'live'      => 'Live',
        'suspended' => 'Suspended',
    ];

    /** Bootstrap colour per site status. */
    public const STATUS_COLORS = [
        'draft'     => 'secondary',
        'demo'      => 'info',
        'live'      => 'success',
        'suspended' => 'danger',
    ];

    public static function label(array $list, ?string $key): string
    {
        return $list[$key] ?? (string) $key;
    }

    /** Comma list of keys for Validator's "in:" rule. */
    public static function keys(array $list): string
    {
        return implode(',', array_keys($list));
    }
}
