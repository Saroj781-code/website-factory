<?php
declare(strict_types=1);

namespace Engine;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TwigFactory
{
    /**
     * Loads layouts/ as the main namespace and sections/ as "@sections".
     * Autoescape is always "html"; only our own template files are compiled.
     */
    public static function create(string $root, bool $debug): Environment
    {
        $loader = new FilesystemLoader($root . '/layouts');
        $loader->addPath($root . '/sections', 'sections');
        foreach (LayoutRegistry::PARTS as $dir) {
            $loader->addPath($root . '/layouts/' . $dir, $dir); // @headers, @footers, @elements
        }

        $twig = new Environment($loader, [
            'cache'            => $root . '/cache/twig',
            'autoescape'       => 'html',
            'auto_reload'      => true,   // recompile when a template file changes
            'strict_variables' => $debug, // typos fail loudly while developing
            'debug'            => $debug,
        ]);
        $twig->addExtension(new TwigExtension());
        return $twig;
    }
}
