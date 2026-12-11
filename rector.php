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
	->withRules([
		\Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector::class,
		\Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector::class,
		\Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector::class,
		\Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector::class,
		\Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\PrivateMethodReturnTypeFromStrictNewArrayRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNativeCallRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\AddMethodCallBasedStrictParamTypeRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector::class,
		\Rector\Php83\Rector\ClassConst\AddTypeToConstRector::class,
		\Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictSetUpRector::class,
		\Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeBasedOnPHPUnitDataProviderRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnNullableTypeRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictNewArrayRector::class,
	])
	->withPhpSets(php81: true)
	->withTypeCoverageLevel(0)
	->withSets([
		// NextcloudSets::NEXTCLOUD_30,
	]);
