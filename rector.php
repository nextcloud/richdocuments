<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Nextcloud\Rector\Set\NextcloudSets;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
	->withPaths([
		__DIR__ . '/appinfo',
		__DIR__ . '/lib',
		__DIR__ . '/tests',
	])
	->withPhpSets(php81: true)
	->withRules([
		\Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector::class,
		\Rector\DeadCode\Rector\TryCatch\RemoveDeadTryCatchRector::class,
		\Rector\DeadCode\Rector\Switch_\RemoveDuplicatedCaseInSwitchRector::class,
		\Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector::class,
		\Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector::class,
		\Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector::class,
		\Rector\DeadCode\Rector\ClassConst\RemoveUnusedPrivateClassConstantRector::class,
		\Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector::class,
		\Rector\DeadCode\Rector\Property\RemoveUnusedPrivatePropertyRector::class,
		\Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector::class,
		\Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector::class,
	])
	->withTypeCoverageLevel(0)
	->withSets([
		// NextcloudSets::NEXTCLOUD_30,
	]);
