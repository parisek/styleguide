<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

/**
 * `Styleguide::renderObserved()` refuses because the host owns part of the
 * render path (`component_*`, `page_*` or a concrete `component_<id>`).
 *
 * A subclass of `LogicException`, so a caller that catches that keeps
 * working. `Doctor::runFor()` reports it as a `twig` notice: the host set
 * this up on purpose, and the configuration is not broken.
 *
 * @api
 */
final class UnobservableRenderException extends \LogicException {}
