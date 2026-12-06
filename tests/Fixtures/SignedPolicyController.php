<?php

declare(strict_types=1);

namespace Infocyph\Webrick\Tests\Fixture;

use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

final class SignedPolicyController
{
    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function report(Request $request, int $id): Response
    {
        $type = $request->getAttribute('negotiated.type');

        return new Response(200, str_repeat('report:' . $id . ';', 512), [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'private, no-store',
            'X-Policy' => is_string($type) ? $type : 'missing',
        ]);
    }
}
