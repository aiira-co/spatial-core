<?php
declare(strict_types=1);

namespace Spatial\Swoole\Bridge;


use Dflydev\FigCookies\SetCookie;
use Dflydev\FigCookies\SetCookies;
use OpenSwoole\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class ResponseMerger
{
    const FSTAT_MODE_S_IFIFO = 0010000;

    public function toSwoole(ResponseInterface $psrResponse, Response $swooleResponse): Response
    {
        $this->mergeInto($psrResponse, $swooleResponse);

        return $swooleResponse;
    }

    /**
     * Copy status, non-cookie headers (including CORS), cookies, then body.
     *
     * Cookie conversion is isolated so a host-only Set-Cookie (null domain/path)
     * cannot prevent CORS headers or the JSON body from being sent.
     *
     * @param object $swooleResponse OpenSwoole response (status/header/cookie/write)
     */
    private function mergeInto(ResponseInterface $psrResponse, object $swooleResponse): void
    {
        $swooleResponse->status($psrResponse->getStatusCode());

        $this->copyHeaders($psrResponse, $swooleResponse);
        $this->copyBody($psrResponse, $swooleResponse);
    }

    private function copyHeaders(ResponseInterface $psrResponse, object $swooleResponse): void
    {
        if (empty($psrResponse->getHeaders())) {
            return;
        }

        $psrResponseWithoutCookies = $psrResponse->withoutHeader('Set-Cookie');

        foreach ($psrResponseWithoutCookies->getHeaders() as $key => $headerArray) {
            $swooleResponse->header((string)$key, implode('; ', $headerArray));
        }

        $this->setCookies($swooleResponse, $psrResponse);
    }

    private function setCookies(object $swooleResponse, ResponseInterface $psrResponse): void
    {
        if (!$psrResponse->hasHeader('Set-Cookie')) {
            return;
        }

        try {
            $setCookies = SetCookies::fromSetCookieStrings($psrResponse->getHeader('Set-Cookie'));
            foreach ($setCookies->getAll() as $setCookie) {
                try {
                    $swooleResponse->cookie(...self::cookieArguments($setCookie));
                } catch (Throwable $exception) {
                    error_log('Spatial OpenSwoole cookie bridge failed: ' . $exception->getMessage());
                }
            }
        } catch (Throwable $exception) {
            error_log('Spatial OpenSwoole cookie parse failed: ' . $exception->getMessage());
        }
    }

    /**
     * OpenSwoole cookie() requires string domain/path; FigCookies uses null for
     * host-only cookies. PHP 8.5 TypeError otherwise fires after status() and
     * before CORS headers / body are copied.
     *
     * @return array{0: string, 1: string, 2: int, 3: string, 4: string, 5: bool, 6: bool, 7: string}
     */
    public static function cookieArguments(SetCookie $setCookie): array
    {
        return [
            $setCookie->getName(),
            $setCookie->getValue() ?? '',
            $setCookie->getExpires(),
            $setCookie->getPath() ?? '/',
            $setCookie->getDomain() ?? '',
            $setCookie->getSecure(),
            $setCookie->getHttpOnly(),
            $setCookie->getSameSite()?->asString() !== null
                ? substr($setCookie->getSameSite()->asString(), strlen('SameSite='))
                : '',
        ];
    }

    private function copyBody(ResponseInterface $psrResponse, object $swooleResponse): void
    {
        if ($psrResponse->getBody()->getSize() == 0) {
            $this->copyBodyIfIsAPipe($psrResponse, $swooleResponse);
            return;
        }

        if ($psrResponse->getBody()->isSeekable()) {
            $psrResponse->getBody()->rewind();
        }

        $swooleResponse->write($psrResponse->getBody()->getContents());
    }

    private function copyBodyIfIsAPipe(ResponseInterface $psrResponse, object $swooleResponse): void
    {
        $resource = $psrResponse->getBody()->detach();

        if (!is_resource($resource)) {
            return;
        }

        if ($this->isPipe($resource)) {
            while (!feof($resource)) {
                $buff = fread($resource, 8192);
                !empty($buff) && $swooleResponse->write($buff);
            }
            pclose($resource);
        }
    }

    private function isPipe($resource): bool
    {
        $stat = fstat($resource);
        return (isset($stat['mode']) && ($stat['mode'] & self::FSTAT_MODE_S_IFIFO) !== 0);
    }
}
