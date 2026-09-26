<?php
declare(strict_types=1);

namespace Engine;

/**
 * The design-system vocabulary: Basic choices, the Advanced tokens (with their
 * type and label), and what each Basic choice sets. ThemeCompiler resolves a
 * theme against this; the Design tab builds its controls from it.
 */
final class ThemeSchema
{
    /** Basic choices: key => [label, options (value => label)]. font_pair options come from FontLibrary. */
    public const CHOICES = [
        'background' => ['Background', ['light' => 'Light', 'tint' => 'Soft tint', 'dark' => 'Dark']],
        'layout'     => ['Layout', ['full' => 'Full width', 'boxed' => 'Boxed']],
        'font_pair'  => ['Fonts', []],
        'corners'    => ['Corners', ['sharp' => 'Sharp', 'soft' => 'Soft', 'round' => 'Round']],
        'shadows'    => ['Shadows', ['none' => 'None', 'soft' => 'Soft', 'strong' => 'Strong']],
        'buttons'    => ['Buttons', ['filled' => 'Filled', 'outline' => 'Outline', 'pill' => 'Pill']],
        'spacing'    => ['Spacing', ['compact' => 'Compact', 'normal' => 'Normal', 'airy' => 'Airy']],
        'animation'  => ['Animation', ['off' => 'Off', 'subtle' => 'Subtle', 'rich' => 'Rich']],
    ];

    /** The three brand colours set in Basic. */
    public const BRAND_COLORS = ['primary' => 'Primary', 'secondary' => 'Secondary', 'accent' => 'Accent'];

    /** Advanced groups, in display order. */
    public const GROUPS = [
        'colors'     => 'Colors',
        'typography' => 'Typography',
        'sizes'      => 'Sizes & spacing',
        'buttons'    => 'Buttons',
        'style'      => 'Icons & images',
        'animation'  => 'Animation',
    ];

    /**
     * Advanced tokens: name => [group, type, label, extra].
     * Types: color, font, select (extra = options), length, number (extra = [min, max, step]), bool, shadow.
     */
    public const TOKENS = [
        // Colors
        'bg'                 => ['colors', 'color', 'Background'],
        'surface'            => ['colors', 'color', 'Cards / surface'],
        'text'               => ['colors', 'color', 'Body text'],
        'heading'            => ['colors', 'color', 'Headings'],
        'muted'              => ['colors', 'color', 'Muted text'],
        'border'             => ['colors', 'color', 'Borders'],
        'link'               => ['colors', 'color', 'Links'],
        'success'            => ['colors', 'color', 'Success'],
        'error'              => ['colors', 'color', 'Error'],
        'primary-hover'      => ['colors', 'color', 'Primary — hover'],
        'primary-light'      => ['colors', 'color', 'Primary — light'],
        'primary-dark'       => ['colors', 'color', 'Primary — dark'],
        'primary-contrast'   => ['colors', 'color', 'Text on primary'],
        'secondary-contrast' => ['colors', 'color', 'Text on secondary'],
        'footer-bg'          => ['colors', 'color', 'Footer background'],
        'footer-text'        => ['colors', 'color', 'Footer text'],

        // Typography
        'font-heading'           => ['typography', 'font', 'Heading font'],
        'font-body'              => ['typography', 'font', 'Body font'],
        'font-devanagari'        => ['typography', 'select', 'Hindi (Devanagari) font', ['mukta' => 'Mukta', 'noto-sans-devanagari' => 'Noto Sans Devanagari']],
        'weight-heading'         => ['typography', 'select', 'Heading weight', ['400' => '400 Regular', '600' => '600 Semibold', '700' => '700 Bold']],
        'weight-body'            => ['typography', 'select', 'Body weight', ['400' => '400 Regular', '600' => '600 Semibold']],
        'weight-bold'            => ['typography', 'select', 'Bold text weight', ['600' => '600 Semibold', '700' => '700 Bold']],
        'font-size-base'         => ['typography', 'length', 'Base font size'],
        'type-scale'             => ['typography', 'number', 'Heading scale', [1.1, 1.6, 0.01]],
        'line-height'            => ['typography', 'number', 'Body line height', [1.2, 2.2, 0.05]],
        'line-height-heading'    => ['typography', 'number', 'Heading line height', [0.9, 1.6, 0.05]],
        'letter-spacing-heading' => ['typography', 'length', 'Heading letter spacing'],
        'letter-spacing-body'    => ['typography', 'length', 'Body letter spacing'],
        'heading-transform'      => ['typography', 'select', 'Heading case', ['none' => 'Normal', 'uppercase' => 'UPPERCASE', 'capitalize' => 'Capitalize']],
        'h1'                     => ['typography', 'length', 'H1 size'],
        'h2'                     => ['typography', 'length', 'H2 size'],
        'h3'                     => ['typography', 'length', 'H3 size'],
        'h4'                     => ['typography', 'length', 'H4 size'],
        'h5'                     => ['typography', 'length', 'H5 size'],
        'h6'                     => ['typography', 'length', 'H6 size'],

        // Sizes & spacing
        'radius-card'   => ['sizes', 'length', 'Card radius'],
        'radius-button' => ['sizes', 'length', 'Button radius'],
        'radius-image'  => ['sizes', 'length', 'Image radius'],
        'radius-input'  => ['sizes', 'length', 'Input radius'],
        'shadow'        => ['sizes', 'shadow', 'Shadow'],
        'shadow-lg'     => ['sizes', 'shadow', 'Large shadow'],
        'container'     => ['sizes', 'length', 'Container max width'],
        'boxed-width'   => ['sizes', 'length', 'Boxed layout width'],
        'space-section' => ['sizes', 'length', 'Section padding'],
        'gap'           => ['sizes', 'length', 'Grid gap'],
        'gutter'        => ['sizes', 'length', 'Side padding (mobile)'],

        // Buttons
        'button-gradient'  => ['buttons', 'bool', 'Gradient (primary → accent)'],
        'button-hover'     => ['buttons', 'select', 'Hover effect', ['darken' => 'Darken', 'lift' => 'Lift', 'glow' => 'Glow', 'none' => 'None']],
        'button-size'      => ['buttons', 'select', 'Size', ['sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large']],
        'button-uppercase' => ['buttons', 'bool', 'Uppercase text'],
        'button-weight'    => ['buttons', 'select', 'Text weight', ['400' => '400', '600' => '600', '700' => '700']],

        // Icons & images
        'icon-style'  => ['style', 'select', 'Icon style', ['rounded' => 'Rounded box', 'circle' => 'Circle', 'square' => 'Square', 'soft' => 'Soft tint', 'plain' => 'Plain icon']],
        'image-style' => ['style', 'select', 'Image style', ['rounded' => 'Rounded', 'square' => 'Square', 'shadow' => 'Shadow', 'frame' => 'Frame']],

        // Animation
        'animation-type'     => ['animation', 'select', 'Type', ['fade' => 'Fade', 'slide' => 'Slide up', 'zoom' => 'Zoom']],
        'animation-duration' => ['animation', 'number', 'Duration (ms)', [150, 1500, 50]],
    ];

    /** Values every theme starts from, before choices and presets. */
    public const DEFAULTS = [
        'font-devanagari'        => 'mukta',
        'weight-heading'         => '700',
        'weight-body'            => '400',
        'weight-bold'            => '700',
        'font-size-base'         => '16px',
        'type-scale'             => '1.25',
        'line-height'            => '1.65',
        'line-height-heading'    => '1.2',
        'letter-spacing-heading' => '-0.01em',
        'letter-spacing-body'    => '0em',
        'heading-transform'      => 'none',
        'container'              => '1160px',
        'boxed-width'            => '1280px',
        'button-gradient'        => '0',
        'button-hover'           => 'darken',
        'button-size'            => 'md',
        'button-uppercase'       => '0',
        'button-weight'          => '600',
        'icon-style'             => 'rounded',
        'image-style'            => 'rounded',
        'animation-type'         => 'fade',
        'animation-duration'     => '600',
        // internal (set by choices, not shown in Advanced)
        'button-style'           => 'filled',
        'layout'                 => 'full',
        'animation-level'        => 'subtle',
    ];

    /** What each Basic choice sets. font_pair and background are handled by ThemeCompiler. */
    public const CHOICE_TOKENS = [
        'layout' => [
            'full'  => ['layout' => 'full'],
            'boxed' => ['layout' => 'boxed'],
        ],
        'corners' => [
            'sharp' => ['radius-card' => '0px', 'radius-button' => '0px', 'radius-image' => '0px', 'radius-input' => '0px'],
            'soft'  => ['radius-card' => '12px', 'radius-button' => '8px', 'radius-image' => '12px', 'radius-input' => '8px'],
            'round' => ['radius-card' => '22px', 'radius-button' => '16px', 'radius-image' => '22px', 'radius-input' => '14px'],
        ],
        'shadows' => [
            'none'   => ['shadow' => 'none', 'shadow-lg' => 'none'],
            'soft'   => ['shadow' => '0 1px 2px var(--shadow-color), 0 8px 24px var(--shadow-color)', 'shadow-lg' => '0 4px 10px var(--shadow-color), 0 24px 48px var(--shadow-color)'],
            'strong' => ['shadow' => '0 2px 4px var(--shadow-color-strong), 0 14px 32px var(--shadow-color-strong)', 'shadow-lg' => '0 8px 16px var(--shadow-color-strong), 0 32px 64px var(--shadow-color-strong)'],
        ],
        'buttons' => [
            'filled'  => ['button-style' => 'filled'],
            'outline' => ['button-style' => 'outline'],
            'pill'    => ['button-style' => 'filled', 'radius-button' => '999px'],
        ],
        'spacing' => [
            'compact' => ['space-section' => 'clamp(2.5rem, 6vw, 4rem)', 'gap' => '1rem', 'gutter' => '1rem'],
            'normal'  => ['space-section' => 'clamp(3.5rem, 8vw, 6rem)', 'gap' => '1.5rem', 'gutter' => '1.25rem'],
            'airy'    => ['space-section' => 'clamp(4.5rem, 11vw, 8.5rem)', 'gap' => '2.25rem', 'gutter' => '1.5rem'],
        ],
        'animation' => [
            'off'    => ['animation-level' => 'off'],
            'subtle' => ['animation-level' => 'subtle', 'animation-duration' => '600'],
            'rich'   => ['animation-level' => 'rich', 'animation-duration' => '800'],
        ],
    ];

    /** Tokens that become <body> classes instead of (or as well as) CSS variables. */
    public const CLASS_TOKENS = [
        'layout'          => 'layout',
        'button-style'    => 'btn',
        'button-hover'    => 'hover',
        'icon-style'      => 'icons',
        'image-style'     => 'images',
        'animation-level' => 'anim',
        'animation-type'  => 'anim',
    ];

    public static function group(string $token): ?string
    {
        return self::TOKENS[$token][0] ?? null;
    }

    /** @return string[] token names of an Advanced group */
    public static function tokensIn(string $group): array
    {
        return array_keys(array_filter(self::TOKENS, fn ($t) => $t[0] === $group));
    }
}
