<?php

declare(strict_types=1);

namespace OCI\Banner\Controller;

use OCI\Compliance\Service\TcfVendorCatalog;
use OCI\Http\Handler\RequestHandlerInterface;
use OCI\Http\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /app/banners/tcf-vendors — the vendor list the banner page's TCF vendor
 * picker chooses from: the live IAB vendors with the purposes they declare,
 * Google's ATP providers, and the purpose names.
 *
 * Public IAB and Google data, the same list every site's banner loads, so it
 * is not site-scoped; it is fetched only when the picker is opened. A site's
 * own selection is part of its banner settings (allowed_vendors,
 * allowed_google_vendors) and is saved with them.
 */
final class TcfVendorListHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly TcfVendorCatalog $catalog,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getAttribute('user') === null) {
            return ApiResponse::error('Unauthorized', 401);
        }
        if (!$this->catalog->isAvailable()) {
            return ApiResponse::error('The vendor list is not available right now. Try again in a moment.', 503);
        }

        $vendors = [];
        foreach ($this->catalog->vendors() as $v) {
            $vendors[] = [
                'id' => $v['id'],
                'name' => $v['name'],
                // Purposes asked for under consent, and under legitimate interest.
                'p' => $v['purposes'],
                'l' => $v['legIntPurposes'],
                'sf' => $v['specialFeatures'],
            ];
        }
        $google = [];
        foreach ($this->catalog->googleVendors() as $g) {
            $google[] = ['id' => $g['id'], 'name' => $g['name']];
        }

        return ApiResponse::success([
            'vendors' => $vendors,
            'google' => $google,
            'purposes' => (object) $this->catalog->purposes(),
            'specialFeatures' => (object) $this->catalog->specialFeatures(),
        ]);
    }
}
