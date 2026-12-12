<?php

/**
 * Server-side permission map. Every protected route names a permission and the
 * `permission:` middleware checks it here — the frontend hiding a button is a
 * convenience, never the control.
 *
 * Roles come from the BRD. The admin panel currently only surfaces
 * admin / super_admin; the remaining roles are wired for the screens to come.
 */

$view = [
    'organizations.view', 'vendors.view', 'auctions.view', 'lots.view',
    'bids.view', 'reports.view', 'tokens.view',
    // Every staff role gets its own inbox; NotificationController scopes to the caller.
    'notifications.view',
];

$liveView = [
    'auction.live.view', 'auction.live.audit', 'auction.participant.view',
    'auction.bid.view', 'auction.integrity.view', 'auction.result.view',
];

$liveControl = [
    'auction.live.start', 'auction.live.close_slot',
    'auction.live.next_slot', 'auction.live.force_close',
];

return [

    // These role boundaries are authentication boundaries as well as
    // authorization boundaries. A public token must never be minted for an
    // internal account, and an admin token must never be minted for a buyer or
    // seller account.
    'public_roles' => ['buyer', 'seller'],

    'admin_roles' => [
        'super_admin',
        'admin',
        'operations',
        'compliance',
        'procurement_manager',
        'warranty_manager',
        'finance_manager',
        'technical_evaluator',
        'auditor',
    ],

    'permissions' => [

        'super_admin' => ['*'],

        'admin' => [
            ...$view,
            ...$liveView, ...$liveControl,
            'organizations.create', 'organizations.update', 'organizations.submit',
            'organizations.delete',
            'vendors.approve', 'vendors.reject', 'vendors.suspend', 'vendors.update',
            'auctions.create', 'auctions.update', 'auctions.submit',
            'auctions.approve', 'auctions.send_back', 'auctions.reject',
            'auctions.publish', 'auctions.extend', 'auctions.close', 'auctions.delete',
            'lots.manage',
            'tokens.create', 'tokens.revoke',
            'notifications.view',
            'orders.view', 'orders.manage',
            'wallet.view_any', 'emd.manage',
            'audit.view', 'auction.result.view', 'winner.manage', 'fallback.manage', 'emd.refund', 'emd.forfeit', 'settlement.approve', 'settlement.complete',
            'claims.view', 'claims.create', 'claims.update', 'claims.acknowledge', 'claims.assign', 'claims.approve', 'claims.reject', 'claims.close', 'claims.reopen', 'claims.override', 'claims.revoke', 'claims.financial_approve',
            'platform.config.update', 'otp.settings.manage', 'kyb.view', 'kyb.review', 'kyb.approve', 'kyb.reject', 'kyb.retry', 'kyb.settings.manage', 'kyb.audit.view',
        ],

        'operations' => [
            ...$view,
            ...$liveView, ...$liveControl,
            'organizations.create', 'organizations.update', 'organizations.submit',
            'vendors.approve', 'vendors.reject', 'vendors.suspend', 'vendors.update',
            'auctions.create', 'auctions.update', 'auctions.submit',
            'auctions.approve', 'auctions.send_back', 'auctions.reject',
            'auctions.publish', 'auctions.extend', 'auctions.close',
            'lots.manage',
            'tokens.create', 'tokens.revoke',
            'notifications.view',
            'orders.view', 'orders.manage', 'kyb.view', 'kyb.review', 'kyb.approve', 'kyb.reject', 'kyb.retry', 'kyb.audit.view',
            'wallet.view_any', 'emd.manage',
            'audit.view', 'auction.result.view', 'winner.manage', 'fallback.manage', 'emd.refund', 'emd.forfeit', 'settlement.approve', 'settlement.complete',
            'claims.view', 'claims.create', 'claims.update', 'claims.acknowledge', 'claims.assign',
        ],

        'compliance' => [
            ...$view,
            'vendors.approve', 'vendors.reject', 'vendors.suspend', 'vendors.update',
            'audit.view', 'auction.result.view',
            'claims.view',
            'notifications.view', 'kyb.view',
        ],

        'buyer' => [
            'auctions.view', 'lots.view', 'bids.view',
            'bids.place', 'bids.proxy',
            'emd.lock',
            'wallet.view', 'wallet.topup',
            'watchlist.manage', 'interest.mark',
            'orders.view_own', 'orders.pay',
            'profile.manage', 'notifications.view', 'kyb.view', 'kyb.manual_review',
        ],

        'seller' => [
            'auctions.view', 'lots.view', 'bids.view',
            'auctions.create', 'auctions.update', 'auctions.submit',
            'lots.manage',
            'wallet.view', 'orders.view_own',
            'profile.manage', 'notifications.view', 'kyb.view', 'kyb.manual_review',
        ],

        'procurement_manager' => [
            ...$view,
            'auctions.create', 'auctions.update', 'auctions.submit',
            'lots.manage', 'orders.view',
            'claims.view', 'claims.create', 'claims.update', 'claims.acknowledge', 'claims.assign',
        ],

        'warranty_manager' => [
            ...$view,
            'claims.view', 'claims.create', 'claims.update', 'claims.acknowledge', 'claims.assign',
            'claims.approve', 'claims.reject', 'claims.close', 'claims.reopen',
        ],

        'finance_manager' => [
            ...$view,
            'wallet.view_any', 'emd.manage', 'orders.view', 'orders.manage', 'auction.result.view', 'emd.refund', 'emd.forfeit', 'settlement.approve', 'settlement.complete',
            'payments.manage',
            'claims.view', 'claims.financial_approve',
        ],

        'technical_evaluator' => [
            ...$view,
            'auctions.evaluate',
            'claims.view', 'claims.create', 'claims.update', 'claims.acknowledge', 'claims.assign',
        ],

        'auditor' => [
            ...$view,
            ...$liveView,
            'audit.view', 'wallet.view_any', 'orders.view',
        ],
    ],

    /** Labels for the admin panel's role switcher. */
    'labels' => [
        'super_admin' => 'Super Admin',
        'admin' => 'Admin',
        'operations' => 'Operations Manager',
        'compliance' => 'Compliance Officer',
        'buyer' => 'Buyer',
        'seller' => 'Seller',
        'procurement_manager' => 'Procurement Manager',
        'warranty_manager' => 'Warranty Manager',
        'finance_manager' => 'Finance Controller',
        'technical_evaluator' => 'Technical Evaluator',
        'auditor' => 'Auditor',
    ],
];
