<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

/** One place where a request from outside reaches module code. */
final class EntryPoint
{
    public const REST = 'rest';
    public const CONTROLLER = 'controller';
    public const ROUTER = 'router';
    public const ADMIN_CONTROLLER = 'admin_controller';
    public const GRAPHQL = 'graphql';
    public const PLUGIN = 'plugin';
    public const OBSERVER = 'observer';
    public const STRAY_SCRIPT = 'stray_script';
    public const BUNDLED_APP = 'bundled_app';
    public const CRON = 'cron';
    public const CONSUMER = 'consumer';
    public const TEMPLATE_DIRECTIVE = 'template_directive';

    public const LABELS = [
        self::REST => 'REST route',
        self::CONTROLLER => 'Frontend controller',
        self::ROUTER => 'Custom router',
        self::ADMIN_CONTROLLER => 'Admin controller',
        self::GRAPHQL => 'GraphQL operation',
        self::PLUGIN => 'Plugin on a reachable class',
        self::OBSERVER => 'Observer on a guest event',
        self::STRAY_SCRIPT => 'Script under pub/',
        self::BUNDLED_APP => 'Web application under pub/',
        self::CRON => 'Cron job (second order)',
        self::CONSUMER => 'Queue consumer (second order)',
        self::TEMPLATE_DIRECTIVE => 'Template filter call',
    ];

    /** Flags with a plain-English meaning, shown in reports. */
    public const FLAG_TEXT = [
        'csrf_exempt' => 'CSRF check switched off (validateForCsrf returns true)',
        'webhook' => 'looks like a webhook or payment callback',
        'no_signature_check' => 'webhook with no visible signature or secret check',
        'missing_admin_resource' => 'no ADMIN_RESOURCE, so any admin user can call it',
        'not_backend_action' => 'admin URL whose class is not a backend action, so the admin login check may not run',
        'isallowed_true' => '_isAllowed() returns true, so any admin user can call it',
        'second_order' => 'runs later on data a guest request can write',
        'preference_override' => 'core handler replaced by a preference',
        'extended' => 'core entry point with custom or private code attached',
        'customer_bound' => 'customer ID forced from the token',
        'upload_dir_php' => 'PHP file in pub/media, pub/static or an upload folder, a common web shell location',
        'bundled_app' => 'a separate web application under pub/ with its own security releases; check it is on the latest one',
        'state_change_on_get' => 'changes data on a GET request with no form key check, so a link can make a logged-in user do it (CSRF)',
        'admin_state_change_on_get' => 'admin action that changes data on a GET request with no form key check; only the admin secret URL key stops CSRF',
        'auth_off_by_default' => 'its access check runs only when a setting is on, and the setting is off by default',
        'unfiltered_read' => 'returns stored records to anyone with no visible status, active or store filter',
        'discloses_platform' => 'tells anyone the Magento or module version',
        'tls_verify_off' => 'switches off TLS certificate checks on an outgoing request, so a network attacker can read or change it',
        'forwards_request' => 'sends an anonymous request body on to another server with no signature check (an open relay)',
        'path_from_url' => 'turns a URL into a file path with no check that it stays inside its folder (path traversal)',
        'no_owner_check' => 'loads an order, cart, customer, address or payment record by an ID from the request with no visible check that it belongs to the caller',
    ];

    /**
     * @param list<string> $flags
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly string $type,
        public readonly string $route,
        public readonly ?string $httpMethod,
        public readonly string $auth,
        public readonly string $authBasis,
        public readonly string $module,
        public readonly string $origin,
        public readonly ?string $handlerClass,
        public readonly ?string $handlerMethod,
        public readonly ?string $file,
        public readonly ?int $line,
        public readonly bool $resolved,
        public readonly ?string $unresolvedReason = null,
        public array $flags = [],
        public array $extra = [],
    ) {}

    /** Stable ID, the same on base and head when nothing about the entry changed. */
    public function id(): string
    {
        return 'ep-' . substr(sha1(implode('|', [$this->type, $this->route, $this->httpMethod ?? '', $this->module, $this->handlerClass ?? '', $this->handlerMethod ?? ''])), 0, 12);
    }

    public function flag(string $flag): void
    {
        if (!in_array($flag, $this->flags, true)) {
            $this->flags[] = $flag;
        }
    }

    public function has(string $flag): bool
    {
        return in_array($flag, $this->flags, true);
    }

    public function isSecondOrder(): bool
    {
        return $this->type === self::CRON || $this->type === self::CONSUMER;
    }

    public function handler(): string
    {
        if ($this->handlerClass === null) {
            return '(unresolved)';
        }

        return $this->handlerMethod === null ? $this->handlerClass : $this->handlerClass . '::' . $this->handlerMethod;
    }

    public function display(): string
    {
        return $this->httpMethod === null ? $this->route : $this->httpMethod . ' ' . $this->route;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'type' => $this->type,
            'route' => $this->route,
            'http_method' => $this->httpMethod,
            'auth' => $this->auth,
            'auth_basis' => $this->authBasis,
            'module' => $this->module,
            'origin' => $this->origin,
            'handler' => ['class' => $this->handlerClass, 'method' => $this->handlerMethod],
            'file' => $this->file,
            'line' => $this->line,
            'resolved' => $this->resolved,
            'unresolved_reason' => $this->unresolvedReason,
            'flags' => $this->flags,
            'extra' => $this->extra === [] ? new \stdClass() : $this->extra,
        ];
    }
}
