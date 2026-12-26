<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Twig;

use Twig\Extension\AbstractExtension;

/**
 * @internal Marks an environment whose `autoescape` key is on.
 *
 * It adds nothing to a template. Twig derives the name of a compiled template
 * from the classes of the registered extensions. It does not follow the
 * `escape_input` flag of `|typography`, and before Twig 3.31.1 it does not
 * follow the escaping strategy either. Without this class two catalogues in
 * one PHP process, or in one cache directory, share a compiled template, and
 * the first one decides if the second one escapes.
 *
 * It separates key on from key off only. Two catalogues that both have the key
 * on, and set the escaping back in `twig_options` or in their own
 * `TypographyExtension`, need their own process and cache directory.
 */
final class AutoescapeExtension extends AbstractExtension {}
