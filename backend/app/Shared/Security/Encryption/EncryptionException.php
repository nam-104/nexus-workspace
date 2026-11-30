<?php

namespace App\Shared\Security\Encryption;

use RuntimeException;

/**
 * The data keys are missing or malformed, or a payload cannot be read with them. Never carries a key or a plain value.
 */
class EncryptionException extends RuntimeException {}
