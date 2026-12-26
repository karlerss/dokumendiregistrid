<?php

namespace App\Lib\Parser;

use Carbon\Carbon;
use RuntimeException;

class SignatureParser
{
    public function __construct(private string $path) {}

    public function signatures(): array
    {
        $doc = simplexml_load_file($this->path, options: LIBXML_NONET);
        if ($doc === false) {
            throw new RuntimeException('Invalid signature XML.');
        }
        $doc->registerXPathNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
        $signatures = [];
        foreach ($doc->xpath('//ds:Signature') as $signature) {
            $signature->registerXPathNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
            $certificate = $signature->xpath('./ds:KeyInfo/ds:X509Data/ds:X509Certificate')[0] ?? null;
            $time = $signature->xpath('./ds:Object//*[local-name()="SigningTime"]')[0] ?? null;
            if ($certificate === null || trim((string)$time) === '') {
                throw new RuntimeException('Incomplete signature metadata.');
            }
            $pem = "-----BEGIN CERTIFICATE-----\n"
                . chunk_split(preg_replace('/\s+/', '', (string)$certificate), 64, "\n")
                . '-----END CERTIFICATE-----';
            $subject = openssl_x509_parse($pem)['subject'] ?? null;
            if (!$subject) {
                throw new RuntimeException('Invalid signing certificate.');
            }
            $signatures[] = [
                'name' => isset($subject['GN'], $subject['SN'])
                    ? $subject['GN'] . ' ' . $subject['SN'] : $subject['CN'],
                'pno' => $subject['serialNumber'] ?? '',
                'signing_time' => Carbon::parse((string)$time)->toDateTimeString(),
            ];
        }
        if (!$signatures) {
            throw new RuntimeException('No readable signatures in the signature file.');
        }
        return $signatures;
    }
}
