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
		\Rector\PHPUnit\CodeQuality\Rector\MethodCall\RemoveExpectAnyFromMockRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\Class_\PropertyCreateMockToCreateStubRector::class,
		\Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\Expression\DecorateWillReturnMapWithExpectsMockRector::class,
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
	->withRules([
		\Rector\PHPUnit\CodeQuality\Rector\Class_\NarrowUnusedSetUpDefinedPropertyRector::class,
		\Rector\PHPUnit\CodeQuality\Rector\ClassMethod\BareCreateMockAssignToDirectUseRector::class,
	])
	->withSets([
		// NextcloudSets::NEXTCLOUD_30,
	])
	->withRules([
		\Rector\Php82\Rector\Class_\ReadOnlyClassRector::class,
		\Rector\TypeDeclaration\Rector\Class_\AddTestsVoidReturnTypeWhereNoReturnRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstAndStrictReturnsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanStrictReturnsRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictParamRector::class,
		\Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector::class,
		\Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector::class,
	]);
