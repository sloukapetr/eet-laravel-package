<?php

declare(strict_types=1);

namespace SloukaPetr\Eet;

use DOMDocument;
use DOMElement;
use DOMNode;

final class ResponseVerifier
{
    public function passes(string $xml, string $environment): bool
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($loaded !== true || $document->doctype !== null) {
            return false;
        }

        $certificate = $this->embeddedCertificate($document);

        if ($certificate === null || ! $this->signatureIsValid($document, $certificate)) {
            return false;
        }

        return $this->chainsToEnvironment($certificate, $environment);
    }

    private function signatureIsValid(DOMDocument $document, string $certificate): bool
    {
        $signature = $this->onlyElement($document, SoapNamespaces::DS, 'Signature');
        $signedInfo = $signature instanceof DOMElement
            ? $this->onlyChild($signature, SoapNamespaces::DS, 'SignedInfo')
            : null;
        $signatureValue = $signature instanceof DOMElement
            ? $this->onlyChild($signature, SoapNamespaces::DS, 'SignatureValue')
            : null;

        if (! $signedInfo instanceof DOMElement || ! $signatureValue instanceof DOMElement) {
            return false;
        }

        if (! $this->digestMatches($document, $signedInfo)) {
            return false;
        }

        $canonical = $this->canonical($signedInfo);

        if ($canonical === null) {
            return false;
        }

        $rawSignature = base64_decode(preg_replace('/\s+/', '', $signatureValue->textContent) ?? '', true);

        if (! is_string($rawSignature) || $rawSignature === '') {
            return false;
        }

        $verified = openssl_verify($canonical, $rawSignature, $certificate, OPENSSL_ALGO_SHA256);

        while (openssl_error_string() !== false) {
            // OpenSSL error text stays in this method.
        }

        return $verified === 1;
    }

    private function digestMatches(DOMDocument $document, DOMElement $signedInfo): bool
    {
        $method = $this->onlyChild($signedInfo, SoapNamespaces::DS, 'SignatureMethod');
        $reference = $this->onlyChild($signedInfo, SoapNamespaces::DS, 'Reference');

        if (! $method instanceof DOMElement
            || $method->getAttribute('Algorithm') !== SoapNamespaces::SIGNATURE_METHOD
            || ! $reference instanceof DOMElement) {
            return false;
        }

        $transforms = $this->onlyChild($reference, SoapNamespaces::DS, 'Transforms');
        $transform = $transforms instanceof DOMElement
            ? $this->onlyChild($transforms, SoapNamespaces::DS, 'Transform')
            : null;
        $digestMethod = $this->onlyChild($reference, SoapNamespaces::DS, 'DigestMethod');
        $digestValue = $this->onlyChild($reference, SoapNamespaces::DS, 'DigestValue');
        $target = $this->referencedElement($document, $reference->getAttribute('URI'));

        if (! $transform instanceof DOMElement
            || $transform->getAttribute('Algorithm') !== SoapNamespaces::EXC_C14N
            || ! $digestMethod instanceof DOMElement
            || $digestMethod->getAttribute('Algorithm') !== SoapNamespaces::DIGEST
            || ! $digestValue instanceof DOMElement
            || ! $target instanceof DOMElement) {
            return false;
        }

        $canonical = $this->canonical($target, $transform);

        if ($canonical === null) {
            return false;
        }

        $expected = base64_decode(preg_replace('/\s+/', '', $digestValue->textContent) ?? '', true);
        $actual = hash('sha256', $canonical, true);

        return is_string($expected) && strlen($expected) === 32 && hash_equals($expected, $actual);
    }

    private function canonical(DOMElement $node, ?DOMElement $algorithm = null): ?string
    {
        $algorithm ??= $this->onlyChild($node, SoapNamespaces::DS, 'CanonicalizationMethod');

        if (! $algorithm instanceof DOMElement || $algorithm->getAttribute('Algorithm') !== SoapNamespaces::EXC_C14N) {
            return null;
        }

        $prefixes = $this->inclusivePrefixes($algorithm);
        $canonical = $prefixes === null
            ? $node->C14N(true, false)
            : $node->C14N(true, false, null, $prefixes);

        if (! is_string($canonical) || $canonical === '') {
            return null;
        }

        return $canonical;
    }

    /**
     * @return list<string>|null
     */
    private function inclusivePrefixes(DOMElement $algorithm): ?array
    {
        $namespaces = $this->onlyChild($algorithm, SoapNamespaces::EXC_C14N, 'InclusiveNamespaces');

        if (! $namespaces instanceof DOMElement) {
            return null;
        }

        $list = trim($namespaces->getAttribute('PrefixList'));

        if ($list === '') {
            return [];
        }

        $prefixes = preg_split('/\s+/', $list);

        return $prefixes === false ? null : $prefixes;
    }

    private function referencedElement(DOMDocument $document, string $uri): ?DOMElement
    {
        if (! str_starts_with($uri, '#') || strlen($uri) < 2) {
            return null;
        }

        $id = substr($uri, 1);

        foreach ($document->getElementsByTagName('*') as $node) {
            if ($node->getAttributeNS(SoapNamespaces::WSU, 'Id') === $id) {
                return $node;
            }
        }

        return null;
    }

    private function onlyElement(DOMDocument $document, string $namespace, string $localName): ?DOMElement
    {
        $nodes = $document->getElementsByTagNameNS($namespace, $localName);

        if ($nodes->length !== 1) {
            return null;
        }

        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function onlyChild(DOMNode $parent, string $namespace, string $localName): ?DOMElement
    {
        $found = null;

        foreach ($parent->childNodes as $child) {
            if (! $child instanceof DOMElement || $child->namespaceURI !== $namespace || $child->localName !== $localName) {
                continue;
            }

            if ($found instanceof DOMElement) {
                return null;
            }

            $found = $child;
        }

        return $found;
    }

    private function embeddedCertificate(DOMDocument $document): ?string
    {
        $tokens = $document->getElementsByTagNameNS(SoapNamespaces::WSSE, 'BinarySecurityToken');
        $token = $tokens->item(0);

        if (! $token instanceof DOMElement) {
            return null;
        }

        $body = preg_replace('/\s+/', '', $token->textContent) ?? '';

        if ($body === '' || base64_decode($body, true) === false) {
            return null;
        }

        return "-----BEGIN CERTIFICATE-----\n".trim(chunk_split($body, 64, "\n"))."\n-----END CERTIFICATE-----\n";
    }

    /**
     * The access PDFs name the response signer as a certificate issued by
     * I.CA Public CA/RSA 06/2022. The numbers 100001063 and 100000002 are the
     * serial numbers of that subordinate CA and of I.CA Root CA/RSA 05/2022.
     */
    private function chainsToEnvironment(string $certificate, string $environment): bool
    {
        if (! in_array($environment, ['playground', 'production'], true)) {
            return false;
        }

        $leaf = openssl_x509_parse($certificate);
        $issuer = is_array($leaf) ? ($leaf['issuer']['CN'] ?? null) : null;

        if ($issuer !== 'I.CA Public CA/RSA 06/2022') {
            return false;
        }

        $directory = dirname(__DIR__).'/resources/ca/'.$environment;
        $subordinate = $this->authority($directory.'/ica-public-ca-rsa-06-2022.pem', '100001063', 'I.CA Public CA/RSA 06/2022');
        $root = $this->authority($directory.'/ica-root-ca-rsa-05-2022.pem', '100000002', 'I.CA Root CA/RSA 05/2022');

        if ($subordinate === null || $root === null) {
            return false;
        }

        return openssl_x509_verify($certificate, $subordinate) === 1
            && openssl_x509_verify($subordinate, $root) === 1;
    }

    private function authority(string $path, string $serial, string $commonName): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $pem = file_get_contents($path);
        $parsed = is_string($pem) ? openssl_x509_parse($pem) : false;

        if (! is_string($pem) || $pem === '' || ! is_array($parsed)) {
            return null;
        }

        $subject = $parsed['subject']['CN'] ?? null;
        $found = $parsed['serialNumber'] ?? null;

        if ($subject !== $commonName || $found !== $serial) {
            return null;
        }

        return $pem;
    }
}
