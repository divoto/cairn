<?php

declare(strict_types=1);

namespace Divoto\Cairn\Recorders;

/**
 * Records links followed to other sites, by host.
 *
 * Fed by the optional JS beacon, and off until switched on: the server never
 * sees a click that leaves the site, so this is the one thing Cairn records
 * that a visitor's browser has to volunteer beyond measuring a page.
 */
final class OutboundLinks extends Recorder {}
