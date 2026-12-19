<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Fixtures\Integrity;

use DH\Auditor\Integrity\Timestamp\TimestampToken;

/**
 * A time-stamping authority for the tests, run with the openssl command line tool (`openssl ts -reply`) on the
 * certificates of the Tsa/ directory (Tsa/generate.sh writes them again): a root (root.crt), the time-stamping
 * certificate it issued (tsa.crt, tsa.key), a certificate it issued that is not a time-stamping one (plain.crt,
 * plain.key), and a time-stamping certificate issued through an intermediate one (chained-tsa.crt, chained-tsa.key,
 * intermediate.crt). other-root.crt is a root that issued nothing. The keys are test keys, published on purpose.
 */
final class TestTsa
{
    public const string DIRECTORY = __DIR__.'/Tsa';

    public static function isAvailable(): bool
    {
        return \extension_loaded('openssl') && null !== self::binary();
    }

    /**
     * The TimeStampResp the authority gives to a TimeStampReq (DER).
     */
    public static function respond(string $request): string
    {
        $directory = self::workDirectory();
        file_put_contents($directory.'/request.tsq', $request);
        self::run(['ts', '-reply', '-config', $directory.'/tsa.cnf', '-queryfile', $directory.'/request.tsq', '-out', $directory.'/response.tsr']);

        return (string) file_get_contents($directory.'/response.tsr');
    }

    /**
     * A TimeStampReq (DER) of $hash, a hexadecimal SHA-256, with a nonce and certReq.
     */
    public static function request(string $hash): string
    {
        $directory = self::workDirectory();
        self::run(['ts', '-query', '-digest', $hash, '-sha256', '-cert', '-out', $directory.'/request.tsq']);

        return (string) file_get_contents($directory.'/request.tsq');
    }

    /**
     * A time-stamp token (DER) of $hash, a hexadecimal SHA-256, signed with the certificate $signer of the Tsa/
     * directory ("tsa" or "chained-tsa"); without $certificate, the token does not carry it; with $chain, the token
     * carries the intermediate certificate too.
     */
    public static function token(string $hash, string $signer = 'tsa', bool $certificate = true, bool $chain = false): string
    {
        $directory = self::workDirectory($signer, $chain);
        self::run(['ts', '-query', '-digest', $hash, '-sha256', ...$certificate ? ['-cert'] : [], '-out', $directory.'/request.tsq']);
        self::run(['ts', '-reply', '-config', $directory.'/tsa.cnf', '-queryfile', $directory.'/request.tsq', '-token_out', '-out', $directory.'/token.der']);

        return (string) file_get_contents($directory.'/token.der');
    }

    /**
     * A token (DER) of $hash with a valid CMS signature by a certificate that is not a time-stamping one (plain.crt):
     * the TSTInfo of a genuine token, signed again with `openssl cms` (`openssl ts` refuses such a certificate).
     */
    public static function tokenSignedByAnotherCertificate(string $hash): string
    {
        $directory = self::workDirectory();
        file_put_contents($directory.'/tst-info.der', TimestampToken::fromDer(self::token($hash))->tstInfo);
        $fixtures = self::DIRECTORY;
        self::run(['cms', '-sign', '-binary', '-nodetach', '-nosmimecap', '-md', 'sha256', '-econtent_type', '1.2.840.113549.1.9.16.1.4', '-signer', $fixtures.'/plain.crt', '-inkey', $fixtures.'/plain.key', '-in', $directory.'/tst-info.der', '-outform', 'DER', '-out', $directory.'/token.der']);

        return (string) file_get_contents($directory.'/token.der');
    }

    private static function workDirectory(string $signer = 'tsa', bool $chain = false): string
    {
        $directory = sys_get_temp_dir().'/dh_auditor_tsa_'.getmypid();
        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        if (!is_file($directory.'/serial')) {
            file_put_contents($directory.'/serial', "01\n");
        }

        $fixtures = self::DIRECTORY;
        $certs = $chain ? 'certs = '.$fixtures.'/intermediate.crt' : '';
        file_put_contents($directory.'/tsa.cnf', <<<CNF
            [ tsa ]
            default_tsa = tsa_config
            [ tsa_config ]
            serial = {$directory}/serial
            crypto_device = builtin
            signer_cert = {$fixtures}/{$signer}.crt
            signer_key = {$fixtures}/{$signer}.key
            signer_digest = sha256
            default_policy = 1.2.3.4.1
            other_policies = 1.2.3.4.5
            digests = sha256
            accuracy = secs:1
            clock_precision_digits = 3
            ordering = yes
            tsa_name = yes
            ess_cert_id_chain = no
            ess_cert_id_alg = sha256
            {$certs}
            CNF);

        return $directory;
    }

    /**
     * @param list<string> $arguments
     */
    private static function run(array $arguments): void
    {
        $binary = self::binary();
        \assert(null !== $binary);
        $process = proc_open([$binary, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (0 !== proc_close($process)) {
            throw new \RuntimeException('openssl '.implode(' ', $arguments).' failed: '.$output);
        }
    }

    private static function binary(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if (is_executable($directory.'/openssl')) {
                return $directory.'/openssl';
            }
        }

        return null;
    }
}
