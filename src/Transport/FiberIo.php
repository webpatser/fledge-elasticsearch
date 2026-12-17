<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

/**
 * Whether php-fiberio is hooking stream IO in this process.
 *
 * This package never enables fiberio itself: its state is process-global and
 * belongs to the app (or a driver such as fledge-fiber's native MySQL
 * connector, which enables it with Fledge\Loop\FiberIoWaiter and the app's
 * configured hooks). File-backed bodies (Ndjson::fromFile(), response sinks)
 * use plain fopen/fread/fwrite: when fiberio is enabled those park only the
 * current fiber, otherwise they block.
 */
final class FiberIo
{
    public static function active(): bool
    {
        return \extension_loaded('fiberio')
            && \function_exists('FiberIo\\enabled')
            && \FiberIo\enabled();
    }
}
