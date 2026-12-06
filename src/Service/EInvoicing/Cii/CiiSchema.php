<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks the form of a CII XML against the schema of Factur-X 1.09.2, profile EN16931
 * (`config/einvoicing/xsd/`, copied from the atgp/factur-x repository, MIT - provenance in NOTICE)
 * with DOMDocument::schemaValidate(): no schematron (it would need an XSLT 2.0 processor), the rules
 * of the norm a platform applies are CiiRules'. Answers the errors of libxml in plain words, an empty
 * list when the XML is valid.
 */
final readonly class CiiSchema
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/config/einvoicing/xsd/Factur-X_1.09.2_EN16931.xsd')]
        private string $schema,
    ) {
    }

    /** @return list<string> one sentence per error, « Ligne 12 : … » */
    public function errors(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = new \DOMDocument();
            if ('' === trim($xml) || !$document->loadXML($xml, \LIBXML_NONET)) {
                return array_merge(['Le fichier n’est pas un XML bien formé.'], self::messages());
            }
            if ($document->schemaValidate($this->schema)) {
                return [];
            }

            return self::messages();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private static function messages(): array
    {
        $messages = [];
        foreach (libxml_get_errors() as $error) {
            $messages[] = \sprintf('Ligne %d : %s', $error->line, trim($error->message));
        }

        return $messages;
    }
}
