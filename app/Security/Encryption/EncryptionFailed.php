<?php

namespace App\Security\Encryption;

use RuntimeException;

/**
 * A blog secret or key can't be encrypted or decrypted: missing master key, unknown key version,
 * destroyed key, or a value that was altered or moved from where it was written.
 */
class EncryptionFailed extends RuntimeException {}
