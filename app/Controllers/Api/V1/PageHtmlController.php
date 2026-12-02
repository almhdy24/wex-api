<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\PageHtmlService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /{privacy|terms|returns|delivery|contact|faq|delete-account|about}[?lang=en] and GET /api/v1/pages/{slug}/html:
 * the admin-edited page as a complete static HTML document (no JavaScript needed). Thin: the work is in PageHtmlService.
 */
class PageHtmlController extends BaseApiController
{
    public function show(string $slug): ResponseInterface
    {
        $lang = strtolower((string) $this->request->getGet('lang')) === 'en' ? 'en' : 'ar';
        $out  = (new PageHtmlService())->render($slug, $lang);

        $res = $this->response
            ->setStatusCode($out['status'])
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Content-Security-Policy', PageHtmlService::CSP)
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', $out['status'] === 200 ? 'public, max-age=300, must-revalidate' : 'no-cache')
            ->setHeader('Vary', 'Accept-Language');
        if ($out['etag'] !== null) {
            $etag = '"' . $out['etag'] . '"';
            $res->setHeader('ETag', $etag);
            $inm = array_map('trim', explode(',', $this->request->getHeaderLine('If-None-Match')));
            if (in_array($etag, $inm, true) || in_array('W/' . $etag, $inm, true)) {
                return $res->setStatusCode(304)->setBody('');
            }
        }

        return $res->setBody($out['html']);
    }
}
