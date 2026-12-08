<?php
/**
 * tools/call, billed only for work that happened.
 *
 * Billing used to run on the raw request body, before the MCP server had
 * looked at it. So a call on an expired session (which the server then turns
 * away, and the client retries on a fresh one) cost a credit, as did a tool
 * name that does not exist and a call the token's scope then refused. An
 * agent working across a fleet of sites hits all three.
 *
 * Registered ahead of the SDK's own CallToolHandler, so by the time this runs
 * the session is valid. It then:
 *   1. lets unknown tools fall through to the SDK's "method not found", free;
 *   2. asks CreditMeter whether the account may run a paid call at all, which
 *      spends nothing, and answers a refusal as JSON-RPC so the agent reads a
 *      sentence;
 *   3. runs the tool through the SDK's own handler;
 *   4. spends the credit, unless the call was refused before doing anything
 *      or crashed.
 *
 * In the free (WordPress.org) edition there is no plugin-side metering: the
 * only caller left is the WPOS backend with its own key, and any billing is
 * the backend's. The handler still runs there, because it also hands the raw
 * arguments to RequestContext, which the engine tools read; it simply skips
 * CreditMeter (which is not shipped in that edition).
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Capability\RegistryInterface;
use Mcp\Exception\ToolNotFoundException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use WPOS\Chat\Security;
use WPOS\Core\Edition;
use WPOS\SiteMcp\Context\ContextTools;

final class MeteredCallToolHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly CallToolHandler $inner,
        private readonly RegistryInterface $registry
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request instanceof CallToolRequest;
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        \assert($request instanceof CallToolRequest);
        $toolName = $request->name;
        RequestContext::setArguments($request->arguments);

        try {
            $this->registry->getTool($toolName);
        } catch (ToolNotFoundException) {
            return $this->inner->handle($request, $session);
        }

        if (in_array($toolName, ContextTools::FREE_TOOLS, true)) {
            return $this->inner->handle($request, $session);
        }

        // Free edition: no plugin-side metering (CreditMeter is not shipped).
        if (!Edition::allows('site_mcp')) {
            RequestContext::resetRefused();
            return $this->inner->handle($request, $session);
        }

        $authorization = CreditMeter::authorize($toolName);
        if (is_wp_error($authorization)) {
            Security::logEvent('site_mcp_call_refused', [
                'tool'  => $toolName,
                'code'  => $authorization->get_error_code(),
                'token' => RequestContext::tokenId(),
            ]);
            $status = (int) ($authorization->get_error_data()['status'] ?? 402);
            return new Error(
                $request->getId(),
                $status === 503 ? -32002 : -32001,
                $authorization->get_error_message(),
                ['reason' => $authorization->get_error_code(), 'tool' => $toolName]
            );
        }

        RequestContext::resetRefused();
        $result = $this->inner->handle($request, $session);

        // Billed: the tool ran, including when it reported a failure of its own
        // (a missing post, a rejected value), because the work was done.
        // Not billed: a refusal before any work, or a crash, which the SDK
        // answers as a JSON-RPC error rather than a tool result.
        if (!RequestContext::refused() && !$result instanceof Error) {
            CreditMeter::settle($toolName, $authorization);
        }
        return $result;
    }
}
