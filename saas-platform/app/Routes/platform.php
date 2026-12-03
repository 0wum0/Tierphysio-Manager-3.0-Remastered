<?php

declare(strict_types=1);

use Saas\Controllers\TenantAuthController;
use Saas\Controllers\TenantAccountController;
use Saas\Controllers\RegistrationController;
use Saas\Controllers\LegalController;
use Saas\Controllers\DemoController;
use Saas\Controllers\AgentReadyController;

// ── Agent-Readiness (robots, Sitemap, llms.txt, MCP) ────────────────────────
// Markdown-Fassungen (/index.md, /impressum.md …) werden in Application::run()
// auf die HTML-Route umgeschrieben und dort nach Markdown konvertiert.
$router->get('/robots.txt',                        [AgentReadyController::class, 'robots']);
$router->get('/sitemap.xml',                       [AgentReadyController::class, 'sitemap']);
$router->get('/llms.txt',                          [AgentReadyController::class, 'llms']);
$router->get('/.well-known/mcp/server-card.json',  [AgentReadyController::class, 'serverCard']);
$router->get('/.well-known/mcp.json',              [AgentReadyController::class, 'serverCard']);
$router->post('/mcp',                              [AgentReadyController::class, 'mcp']);
$router->get('/mcp',                               [AgentReadyController::class, 'mcpInfo']);
$router->options('/mcp',                           [AgentReadyController::class, 'mcpOptions']);
$router->get('/ueber-uns',                         [AgentReadyController::class, 'about']);
$router->get('/kontakt',                           [AgentReadyController::class, 'contact']);

// ── Landing Page ────────────────────────────────────────────────────────────
$router->get('/', [TenantAuthController::class, 'landing']);

// ── Demo ─────────────────────────────────────────────────────────────────────
$router->get('/demo', [DemoController::class, 'index']);

// ── Tenant Auth ─────────────────────────────────────────────────────────────
$router->get('/login',  [TenantAuthController::class, 'loginForm']);
$router->post('/login', [TenantAuthController::class, 'login']);
$router->get('/logout', [TenantAuthController::class, 'logout']);

// ── Password Reset ───────────────────────────────────────────────────────────
$router->get('/forgot-password',  [TenantAuthController::class, 'forgotForm']);
$router->post('/forgot-password', [TenantAuthController::class, 'forgotSubmit']);
$router->get('/reset-password',   [TenantAuthController::class, 'resetForm']);
$router->post('/reset-password',  [TenantAuthController::class, 'resetSubmit']);

// ── TID Availability Check (AJAX) ────────────────────────────────────────────
$router->get('/check-tid',  [TenantAuthController::class, 'checkTid']);
$router->post('/check-tid', [TenantAuthController::class, 'checkTid']);

// ── Tenant Account (eingeloggte Praxis-Besitzer) ─────────────────────────────
$router->get('/account',           [TenantAccountController::class, 'index']);
$router->post('/account/update',   [TenantAccountController::class, 'update']);
$router->post('/account/password', [TenantAccountController::class, 'changePassword']);
$router->post('/account/plan',     [TenantAccountController::class, 'changePlan']);

// ── Public Registration ──────────────────────────────────────────────────────
// WICHTIG: payment-success muss VOR {plan} stehen — sonst matcht der Wildcard
// "payment-success" als Plan-Slug und löst "Ungültiger Tarif." aus.
$router->get('/register/payment-success', [RegistrationController::class, 'paymentSuccess']);
$router->get('/register',                 [RegistrationController::class, 'index']);
$router->get('/register/{plan}',          [RegistrationController::class, 'form']);
$router->post('/register',                [RegistrationController::class, 'submit']);

// ── Legal / Impressum ────────────────────────────────────────────────────────
$router->get('/legal/{slug}', [LegalController::class, 'view']);
$router->get('/impressum',    [LegalController::class, 'impressum']);
$router->get('/datenschutz',  [LegalController::class, 'datenschutz']);
