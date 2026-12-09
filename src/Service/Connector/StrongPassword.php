<?php

declare(strict_types=1);

namespace App\Service\Connector;

/**
 * The rule a connector password must meet (conception § 17.7.8), recopied from Formatool's
 * App\Validator\StrongPassword: twelve characters at least, one upper case, one lower case, one
 * digit and one other character - and never the login inside it. A pure function: the one other
 * rule, « not the directory password », needs the directory (ConnectorPasswords).
 */
final class StrongPassword
{
    public const int MIN_LENGTH = 12;

    /** What « Connexions à Claude » prints under the field. */
    public const string RULE = 'Au moins 12 caractères, dont une majuscule, une minuscule, un chiffre et un caractère spécial, sans votre identifiant ; jamais votre mot de passe de l’établissement.';

    /** The sentence that refuses the password, or null when it is strong enough. */
    public static function refusal(#[\SensitiveParameter] string $password, string $login): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return \sprintf('Le mot de passe doit compter au moins %d caractères.', self::MIN_LENGTH);
        }
        if (1 !== preg_match('/^(?=.*[A-Z])(?=.*[a-z])(?=.*\d)(?=.*[^A-Za-z0-9]).+$/u', $password)) {
            return 'Le mot de passe doit contenir une majuscule, une minuscule, un chiffre et un caractère spécial.';
        }
        if ('' !== trim($login) && str_contains(mb_strtolower($password), mb_strtolower(trim($login)))) {
            return 'Le mot de passe ne doit pas contenir votre identifiant.';
        }

        return null;
    }
}
