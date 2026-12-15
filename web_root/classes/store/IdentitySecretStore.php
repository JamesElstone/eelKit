<?php
/** eelKit Framework; Copyright (c) 2026 James Elstone; BSD-3-Clause. */
declare(strict_types=1);

final class IdentitySecretStore
{
    /** Immutable references allow database rollback to retain the previous secret. */
    public function put(string $secret): string
    {
        if ($secret === '' || strlen($secret) > 8192) { throw new InvalidArgumentException('Invalid client secret length.'); }
        $reference = bin2hex(random_bytes(24));
        $path = APP_CONFIG . 'identity-secret-' . $reference . '.php';
        $data = '<?php return ' . var_export($secret, true) . ';' . PHP_EOL;
        $handle = fopen($path, 'x');
        if ($handle === false) { throw new RuntimeException('Cannot store the protected secret.'); }
        try {
            chmod($path, 0600);
            if (fwrite($handle, $data) !== strlen($data) || !fflush($handle)) { throw new RuntimeException('Cannot save the protected secret.'); }
        } finally { fclose($handle); }
        return $reference;
    }

    public function get(string $reference): string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $reference)) { throw new RuntimeException('A client secret must be configured.'); }
        $path = APP_CONFIG . 'identity-secret-' . $reference . '.php';
        if (!is_file($path)) { throw new RuntimeException('The protected client secret is unavailable.'); }
        $secret = require $path;
        if (!is_string($secret) || $secret === '') { throw new RuntimeException('Invalid protected client secret.'); }
        return $secret;
    }
}
