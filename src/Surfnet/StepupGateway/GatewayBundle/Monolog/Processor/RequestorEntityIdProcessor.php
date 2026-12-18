<?php

/**
 * Copyright 2026 SURFnet bv
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Surfnet\StepupGateway\GatewayBundle\Monolog\Processor;

use DOMXPath;
use Monolog\LogRecord;
use SAML2\DOMDocumentFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Adds the entityID of the requestor (the Issuer of an incoming AuthnRequest) to the log record's extra data.
 *
 * The Issuer is read from the raw, possibly untrusted SAMLRequest; when signature validation fails the
 * value is unverified, but it still identifies the claimed requestor in the logs.
 *
 * Because the SAMLRequest is untrusted, all input sizes are bounded before inflating/parsing, the Issuer is
 * matched namespace-aware on the document element, and the logged value is sanitized against log forging.
 */
final class RequestorEntityIdProcessor
{
    private const MAX_ENCODED_BYTES = 102400;

    private const MAX_COMPRESSED_BYTES = 65536;

    private const MAX_INFLATED_BYTES = 1048576;

    private const MAX_ENTITY_ID_LENGTH = 1024;

    private const SAML_PROTOCOL_NAMESPACE = 'urn:oasis:names:tc:SAML:2.0:protocol';

    private const SAML_ASSERTION_NAMESPACE = 'urn:oasis:names:tc:SAML:2.0:assertion';

    private ?Request $lastRequest = null;

    private ?string $cachedEntityId = null;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $request = $this->requestStack->getCurrentRequest();

        if (!$request instanceof Request) {
            return $record;
        }

        if ($request !== $this->lastRequest) {
            $this->lastRequest = $request;
            $this->cachedEntityId = $this->extractRequestorEntityId($request);
        }

        if ($this->cachedEntityId !== null) {
            $record->extra['requestor_entity_id'] = $this->cachedEntityId;
        }

        return $record;
    }

    private function extractRequestorEntityId(Request $request): ?string
    {
        try {
            $samlRequest = $request->query->get('SAMLRequest') ?? $request->request->get('SAMLRequest');

            if (!is_string($samlRequest) || strlen($samlRequest) > self::MAX_ENCODED_BYTES) {
                return null;
            }

            $decoded = $this->decode($samlRequest);

            if ($decoded === null) {
                return null;
            }

            // Redirect binding messages are deflated, POST binding messages are not
            $xml = $this->inflate($decoded) ?? $decoded;

            return $this->extractIssuer($xml);
        } catch (Throwable) {
            return null;
        }
    }

    private function decode(string $samlRequest): ?string
    {
        if ($samlRequest === '') {
            return null;
        }

        $decoded = base64_decode($samlRequest, true);

        if ($decoded === false || strlen($decoded) > self::MAX_COMPRESSED_BYTES) {
            return null;
        }

        return $decoded;
    }

    private function extractIssuer(string $xml): ?string
    {
        $document = DOMDocumentFactory::fromString($xml);

        $root = $document->documentElement;

        if ($root === null
            || $root->localName !== 'AuthnRequest'
            || $root->namespaceURI !== self::SAML_PROTOCOL_NAMESPACE
        ) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('saml', self::SAML_ASSERTION_NAMESPACE);

        $issuer = $xpath->query('./saml:Issuer', $root)->item(0);

        $entityId = $this->sanitizeEntityId($issuer?->textContent ?? '');

        return $entityId !== '' ? $entityId : null;
    }

    private function inflate(string $data): ?string
    {
        // Catch any errors gzinflate triggers
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            // Bound the output size to mitigate decompression bombs; output at or over the
            // limit is rejected, as truncated XML would fail parsing anyway
            $inflated = gzinflate($data, self::MAX_INFLATED_BYTES);
        } finally {
            restore_error_handler();
        }

        if ($inflated === false || strlen($inflated) >= self::MAX_INFLATED_BYTES) {
            return null;
        }

        return $inflated;
    }

    private function sanitizeEntityId(string $entityId): string
    {
        $sanitized = preg_replace('/[\x00-\x1F\x7F]/', '', trim($entityId)) ?? '';

        return mb_substr($sanitized, 0, self::MAX_ENTITY_ID_LENGTH);
    }
}
