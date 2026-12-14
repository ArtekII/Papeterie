<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Utils\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Environnement Twig prêt à l'emploi pour les tests unitaires.
 * Enregistre la fonction t() avec le traducteur configuré.
 */
final class TwigTestEnvironment
{
    /** @var string */
    private static $langDir;

    /**
     * Crée un environnement Twig avec la fonction t() traduisible.
     *
     * @param string $locale La locale à utiliser ('fr' par défaut)
     *
     * @return Environment
     */
    public static function create(string $locale = 'fr'): Environment
    {
        self::$langDir = __DIR__ . '/../../app/lang';
        $env = new Environment(new FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $translator = new Translator(self::$langDir, $locale);
        $env->addFunction(new \Twig\TwigFunction('t', [$translator, 'trans']));
        $env->addGlobal('language', $locale);
        return $env;
    }
}
