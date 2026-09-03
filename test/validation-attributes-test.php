<?php

declare(strict_types=1);

/**
 * Validation attributes must load on supported PHP versions and be discovered
 * through their non-attribute abstract base class.
 *
 * Run: php test/validation-attributes-test.php
 */

$autoloaders = [
    dirname(__DIR__) . '/vendor/autoload.php',
    dirname(__DIR__, 3) . '/nx_api/vendor/autoload.php',
    dirname(__DIR__, 3) . '/nx_suite_api/vendor/autoload.php',
];

foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;
        break;
    }
}

require_once dirname(__DIR__) . '/src/common/ValidationAttributes/ValidationAttribute.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/ValidationResult.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/ValidationResultCollection.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/Required.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/Email.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/MinLength.php';
require_once dirname(__DIR__) . '/src/common/ValidationAttributes/Validator.php';

use Spatial\Common\ValidationAttributes\Email;
use Spatial\Common\ValidationAttributes\MinLength;
use Spatial\Common\ValidationAttributes\Required;
use Spatial\Common\ValidationAttributes\Validator;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL  {$message}\n");
        exit(1);
    }

    echo "ok    {$message}\n";
}

$dto = new class {
    #[Required]
    #[Email]
    public string $email = 'not-an-email';

    #[MinLength(8)]
    public string $password = 'short';
};

$result = (new Validator())->validate($dto);
$errors = $result->getErrors();

assertTrue(!$result->isValid(), 'concrete validation attributes are discovered through the base class');
assertTrue(isset($errors['email']), 'email validation runs');
assertTrue(isset($errors['password']), 'minimum-length validation runs');

echo "\nAll validation attribute checks passed.\n";
