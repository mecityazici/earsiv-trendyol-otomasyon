<?php

declare(strict_types=1);

use Mlevent\Fatura\Exceptions\ApiException;
use Mlevent\Fatura\Gib;

/**
 * Fetch a document for the interactive UI without weakening structured-detail
 * callers used by invoice reconciliation. HTML is a read-only fallback only.
 *
 * @return array{data:array|string,title:string,format:'json'|'html',fallback:bool,detailErrorCode:?string}
 */
function fetchGibDocumentView(Gib $gib, mixed $uuidInput, mixed $signedInput): array
{
    if (!is_string($uuidInput)) {
        throw new InvalidArgumentException('UUID değeri geçersiz.');
    }
    $uuid = trim($uuidInput);

    if (!is_string($signedInput) || !in_array($signedInput, ['0', '1'], true)) {
        throw new InvalidArgumentException('Onay durumu seçilmelidir.');
    }
    $signed = $signedInput === '1';

    try {
        return [
            'data' => $gib->getDocument($uuid),
            'title' => 'Belge Detayı',
            'format' => 'json',
            'fallback' => false,
            'detailErrorCode' => null,
        ];
    } catch (ApiException $detailFailure) {
        $detailErrorCode = null;
        if (preg_match('/\bhata\s+kodu\s*:\s*(\d{1,6}-\d{1,6})\b/iu', $detailFailure->getMessage(), $matches) === 1) {
            $detailErrorCode = $matches[1];
        }

        try {
            $html = $gib->getHtml($uuid, $signed);
        } catch (Exception) {
            // Preserve the already-sanitized detail error. The fallback error
            // may contain provider/session context and must not reach the UI.
            throw $detailFailure;
        }

        if (!is_string($html) || trim($html) === '') {
            throw $detailFailure;
        }

        return [
            'data' => $html,
            'title' => 'Belge Görünümü (salt okunur)',
            'format' => 'html',
            'fallback' => true,
            'detailErrorCode' => $detailErrorCode,
        ];
    }
}
