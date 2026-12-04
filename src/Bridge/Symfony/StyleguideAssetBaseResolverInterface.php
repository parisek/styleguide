<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony;

use Symfony\Component\HttpFoundation\Request;

/**
 * Gives the asset base (`twig_context.templateUrl`) of one request.
 *
 * The bundle computes the base from the request: `Request::getBasePath()`,
 * which is right when the host's assets live under its front controller. A
 * host whose assets live somewhere else, for example one build folder per
 * catalogue, has a different base for each request, and `templateUrl` is run
 * truth, so the YAML cannot carry it. Set `styleguide.asset_base_resolver` to
 * the id of a service that implements this interface.
 *
 * The value becomes `templateUrl` for every fixture the catalogue renders, and
 * the base that `iframe.css`, `iframe.js`, `iframe.fonts[]`, the favicon and
 * the logo paths are rebased onto. A fixture sees it as a context variable, so
 * it hides a host Twig global of the same name: return the value that global
 * has for this request.
 *
 * The bundle asks once per request, after `styleguide.config_resolver` (when
 * one is set) has picked the file. A service can therefore read state that the
 * config resolver set for the same request.
 *
 * @api
 */
interface StyleguideAssetBaseResolverInterface
{
    /**
     * @return string|null the asset base for this request: `''`, a root-relative
     *         path (`/build/alpha`) or an absolute `http://` or `https://` URL.
     *         A trailing `/` is removed. `null` keeps the base the bundle
     *         computed from the request.
     */
    public function assetBase(Request $request): ?string;
}
