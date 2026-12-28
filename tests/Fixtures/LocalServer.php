<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use RuntimeException;

/**
 * A small server of the tests' own, run as a child process on this machine (http-fixture-server.php,
 * smtp-fixture-server.php), with a certificate for vi-du.test that is its own authority.
 */
final class LocalServer
{
    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     * @param  array<string, int>  $ports
     */
    private function __construct(private $process, private array $pipes, public readonly string $dir, public readonly array $ports) {}

    public static function start(string $script): self
    {
        $dir = sys_get_temp_dir().'/local-server-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/requests.log', '');
        file_put_contents($dir.'/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nbasicConstraints=critical,CA:TRUE\nsubjectAltName=DNS:vi-du.test\n");
        $config = ['config' => $dir.'/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'ext', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        $key = openssl_pkey_new($config);
        $csr = openssl_csr_new(['commonName' => 'vi-du.test'], $key, $config);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 2, $config), $certificate);
        openssl_pkey_export($key, $private, null, $config);
        file_put_contents($dir.'/ca.pem', $certificate);
        file_put_contents($dir.'/server.pem', $certificate.$private);

        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/'.$script, $dir], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $read = [$pipes[1]];
        $write = $except = null;
        if (! is_resource($process) || stream_select($read, $write, $except, 10) < 1) {
            throw new RuntimeException($script.' did not start');
        }
        $ports = json_decode((string) fgets($pipes[1]), true);
        if (! is_array($ports)) {
            throw new RuntimeException($script.' failed: '.stream_get_contents($pipes[2]));
        }

        return new self($process, $pipes, $dir, $ports);
    }

    /** The authority that vouches for its certificate. */
    public function ca(): string
    {
        return $this->dir.'/ca.pem';
    }

    public function clearLog(): void
    {
        file_put_contents($this->dir.'/requests.log', '');
    }

    /** @return list<array<string, mixed>> what it received since clearLog(), in order */
    public function received(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true), file($this->dir.'/requests.log', FILE_IGNORE_NEW_LINES));
    }

    public function stop(): void
    {
        fclose($this->pipes[0]);   // the server stops when its input closes
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }
}
