<?php

declare(strict_types=1);

// Subscription plans (docs/01-product-overview.md#pricing-and-plans, docs/14). Prices are estimates to test with owners.
// Every plan flag is listed: a flag left out takes the column default (1, on), which would hand
// Starter the public-page add-ons (has_apply_pay, has_trust_sections) on a fresh install.
return [
    ['code' => 'starter', 'name' => 'Starter', 'price_per_branch' => '1500.00', 'max_vehicles' => 2, 'max_branches' => 1, 'has_compliance' => 0, 'has_reports' => 0, 'has_owner_dashboard' => 0, 'has_apply_pay' => 0, 'has_trust_sections' => 0, 'description' => 'One branch, up to 2 cars'],
    ['code' => 'standard', 'name' => 'Standard', 'price_per_branch' => '2000.00', 'max_vehicles' => 5, 'max_branches' => null, 'has_compliance' => 1, 'has_reports' => 1, 'has_owner_dashboard' => 0, 'has_apply_pay' => 1, 'has_trust_sections' => 1, 'description' => 'Up to 5 cars, compliance alerts and reports'],
    ['code' => 'multi_branch', 'name' => 'Multi-branch', 'price_per_branch' => '3000.00', 'max_vehicles' => null, 'max_branches' => null, 'has_compliance' => 1, 'has_reports' => 1, 'has_owner_dashboard' => 1, 'has_apply_pay' => 1, 'has_trust_sections' => 1, 'description' => 'Several branches with the owner dashboard'],
];
