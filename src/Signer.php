<?php

declare(strict_types=1);

namespace SloukaPetr\Eet;

use DOMDocument;
use DOMElement;
use DOMNode;
use SloukaPetr\Eet\Exceptions\CertificateExpired;
use SloukaPetr\Eet\Exceptions\InvalidCertificate;
use Throwable;

final class Signer
{
    public function sign(DOMDocument $document, Certificate $certificate): string
    {
        $body = $this->requiredElement($document, SoapNamespaces::SOAP, 'Body');
        $bodyId = 'id-'.bin2hex(random_bytes(16));
        $body->setAttributeNS(SoapNamespaces::WSU, 'wsu:Id', $bodyId);

        $digest = base64_encode(hash('sha256', $this->canonical($body, ['v4']), true));
        $tokenId = 'X509-'.bin2hex(random_bytes(16));

        $header = $this->requiredElement($document, SoapNamespaces::SOAP, 'Header');
        $security = $document->createElementNS(SoapNamespaces::WSSE, 'wsse:Security');
        $header->appendChild($security);

        $encodedCertificate = $this->encodedCertificate($certificate->certificatePem());

        if ($encodedCertificate === '') {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        $token = $document->createElementNS(
            SoapNamespaces::WSSE,
            'wsse:BinarySecurityToken',
            $encodedCertificate,
        );
        $token->setAttribute('EncodingType', SoapNamespaces::BASE64_ENCODING);
        $token->setAttribute('ValueType', SoapNamespaces::X509_VALUE_TYPE);
        $token->setAttributeNS(SoapNamespaces::WSU, 'wsu:Id', $tokenId);
        $security->appendChild($token);

        $signature = $this->signatureElement($document, $bodyId, $digest, $tokenId);
        $security->appendChild($signature);

        $signedInfo = $signature->getElementsByTagNameNS(SoapNamespaces::DS, 'SignedInfo')->item(0);
        $signatureValue = $signature->getElementsByTagNameNS(SoapNamespaces::DS, 'SignatureValue')->item(0);

        if (! $signedInfo instanceof DOMElement || ! $signatureValue instanceof DOMElement) {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        $ok = false;

        try {
            $signed = '';
            $ok = openssl_sign(
                $this->canonical($signedInfo, ['soapenv', 'v4']),
                $signed,
                $certificate->privateKey(),
                OPENSSL_ALGO_SHA256,
            );
            $this->drainOpensslErrors();
        } catch (CertificateExpired $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->drainOpensslErrors();

            throw new InvalidCertificate('Receipt could not be signed.');
        }

        if (! $ok) {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        if (! is_string($signed) || $signed === '') {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        $signatureValue->textContent = base64_encode($signed);

        $xml = $document->saveXML($document->documentElement);

        if (! is_string($xml) || $xml === '') {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        return $xml;
    }

    private function signatureElement(DOMDocument $document, string $bodyId, string $digest, string $tokenId): DOMElement
    {
        $signature = $document->createElementNS(SoapNamespaces::DS, 'ds:Signature');
        $signedInfo = $document->createElementNS(SoapNamespaces::DS, 'ds:SignedInfo');
        $signature->appendChild($signedInfo);

        $canonicalization = $document->createElementNS(SoapNamespaces::DS, 'ds:CanonicalizationMethod');
        $canonicalization->setAttribute('Algorithm', SoapNamespaces::EXC_C14N);
        $canonicalization->appendChild($this->inclusiveNamespaces($document, 'soapenv v4'));
        $signedInfo->appendChild($canonicalization);

        $method = $document->createElementNS(SoapNamespaces::DS, 'ds:SignatureMethod');
        $method->setAttribute('Algorithm', SoapNamespaces::SIGNATURE_METHOD);
        $signedInfo->appendChild($method);

        $reference = $document->createElementNS(SoapNamespaces::DS, 'ds:Reference');
        $reference->setAttribute('URI', '#'.$bodyId);
        $signedInfo->appendChild($reference);

        $transforms = $document->createElementNS(SoapNamespaces::DS, 'ds:Transforms');
        $reference->appendChild($transforms);
        $transform = $document->createElementNS(SoapNamespaces::DS, 'ds:Transform');
        $transform->setAttribute('Algorithm', SoapNamespaces::EXC_C14N);
        $transform->appendChild($this->inclusiveNamespaces($document, 'v4'));
        $transforms->appendChild($transform);

        $digestMethod = $document->createElementNS(SoapNamespaces::DS, 'ds:DigestMethod');
        $digestMethod->setAttribute('Algorithm', SoapNamespaces::DIGEST);
        $reference->appendChild($digestMethod);
        $reference->appendChild($document->createElementNS(SoapNamespaces::DS, 'ds:DigestValue', $digest));

        $signature->appendChild($document->createElementNS(SoapNamespaces::DS, 'ds:SignatureValue'));

        $keyInfo = $document->createElementNS(SoapNamespaces::DS, 'ds:KeyInfo');
        $signature->appendChild($keyInfo);
        $referenceToken = $document->createElementNS(SoapNamespaces::WSSE, 'wsse:SecurityTokenReference');
        $keyInfo->appendChild($referenceToken);
        $keyReference = $document->createElementNS(SoapNamespaces::WSSE, 'wsse:Reference');
        $keyReference->setAttribute('URI', '#'.$tokenId);
        $keyReference->setAttribute('ValueType', SoapNamespaces::X509_VALUE_TYPE);
        $referenceToken->appendChild($keyReference);

        return $signature;
    }

    private function inclusiveNamespaces(DOMDocument $document, string $prefixList): DOMElement
    {
        $node = $document->createElementNS(SoapNamespaces::EXC_C14N, 'ec:InclusiveNamespaces');
        $node->setAttribute('PrefixList', $prefixList);

        return $node;
    }

    /**
     * @param  list<string>  $prefixes
     */
    private function canonical(DOMNode $node, array $prefixes): string
    {
        $canonical = $node->C14N(true, false, null, $prefixes);

        if (! is_string($canonical) || $canonical === '') {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        return $canonical;
    }

    private function encodedCertificate(string $pem): string
    {
        if (preg_match('/-----BEGIN CERTIFICATE-----(.*)-----END CERTIFICATE-----/s', $pem, $match) !== 1) {
            return '';
        }

        return preg_replace('/\s+/', '', $match[1]) ?? '';
    }

    private function drainOpensslErrors(): void
    {
        while (openssl_error_string() !== false) {
            // OpenSSL error text stays in this method.
        }
    }

    private function requiredElement(DOMDocument $document, string $namespace, string $localName): DOMElement
    {
        $node = $document->getElementsByTagNameNS($namespace, $localName)->item(0);

        if (! $node instanceof DOMElement) {
            throw new InvalidCertificate('Receipt could not be signed.');
        }

        return $node;
    }
}
