<?php

namespace App\Approval;

/**
 * Phase 4.1 UAT remediation: the routing modes a tenant configures, and the classification they imply.
 *
 * The route steps stay the single source of truth for who approves. A mode is a named, canonical set of steps
 * the settings screen writes, so the administrator picks a behaviour ("direct manager only") instead of
 * hand-building it, while a tenant that already built its own steps keeps them and is reported as custom.
 *
 * Classification answers one question only: is project manager approval mandatory for an employee who holds
 * an eligible active project assignment? Administrative routing says no, project based routing says yes.
 * Neither classification grants or removes any RBAC permission.
 */
final class ApprovalRoutingMode
{
    public const DIRECT_MANAGER_ONLY = 'direct_manager_only';

    public const DIRECT_MANAGER_PROJECT_MANAGER = 'direct_manager_project_manager';

    public const PROJECT_MANAGER_ONLY = 'project_manager_only';

    /** Steps the tenant built by hand that do not match a named mode. */
    public const CUSTOM = 'custom';

    /** @var list<string> */
    public const ALL = [self::DIRECT_MANAGER_ONLY, self::DIRECT_MANAGER_PROJECT_MANAGER, self::PROJECT_MANAGER_ONLY, self::CUSTOM];

    public const CLASSIFICATION_ADMINISTRATIVE = 'administrative';

    public const CLASSIFICATION_PROJECT_BASED = 'project_based';

    /** @var list<string> */
    public const CLASSIFICATIONS = [self::CLASSIFICATION_ADMINISTRATIVE, self::CLASSIFICATION_PROJECT_BASED];

    /**
     * The canonical steps of a named mode. Leave keeps the mandatory substitute step it already requires;
     * a permission request never asks for a substitute.
     *
     * @return list<array{source: string, conditions: list<string>, allow_alternative: bool}>|null
     */
    public static function canonicalSteps(string $mode, string $requestType): ?array
    {
        if (! in_array($mode, self::ALL, true) || $mode === self::CUSTOM) {
            return null;
        }
        // Project Manager Only belongs to request types the direct manager does not own (overtime and similar).
        // Leave and permission always keep the direct manager, so there is no canonical form for them.
        if ($mode === self::PROJECT_MANAGER_ONLY && in_array($requestType, [ApprovalRequestType::LEAVE, ApprovalRequestType::PERMISSION], true)) {
            return null;
        }

        $substitute = $requestType === ApprovalRequestType::LEAVE
            ? [self::step(ApprovalStepSource::SUBSTITUTE, ApprovalStepCondition::ALWAYS, false)]
            : [];

        return match ($mode) {
            self::DIRECT_MANAGER_ONLY => [
                ...$substitute,
                self::step(ApprovalStepSource::DIRECT_MANAGER, ApprovalStepCondition::ALWAYS),
            ],
            self::DIRECT_MANAGER_PROJECT_MANAGER => [
                ...$substitute,
                self::step(ApprovalStepSource::DIRECT_MANAGER, ApprovalStepCondition::ALWAYS),
                self::step(ApprovalStepSource::PROJECT_MANAGER, ApprovalStepCondition::HAS_PROJECT),
            ],
            // Project manager first, with the approved direct-manager fallback when the request names no project.
            self::PROJECT_MANAGER_ONLY => [
                ...$substitute,
                self::step(ApprovalStepSource::PROJECT_MANAGER, ApprovalStepCondition::HAS_PROJECT),
                self::step(ApprovalStepSource::DIRECT_MANAGER, ApprovalStepCondition::NO_PROJECT),
            ],
        };
    }

    /** The classification a named mode implies. A custom route is classified from its own steps. */
    public static function classificationOfMode(string $mode): ?string
    {
        return match ($mode) {
            self::DIRECT_MANAGER_ONLY => self::CLASSIFICATION_ADMINISTRATIVE,
            self::DIRECT_MANAGER_PROJECT_MANAGER, self::PROJECT_MANAGER_ONLY => self::CLASSIFICATION_PROJECT_BASED,
            default => null,
        };
    }

    /**
     * The classification of a route that never stored one. Administrative routing is a deliberate choice an
     * administrator makes and saves; it is never inferred, so an older route cannot become a way around the
     * mandatory project manager approval. Such a route is project based until someone says otherwise.
     *
     * @param  list<array{source?: string}>  $steps
     */
    public static function classifyFromSteps(array $steps): string
    {
        return self::CLASSIFICATION_PROJECT_BASED;
    }

    /**
     * The named mode a stored step list corresponds to, or custom.
     *
     * @param  list<array{source?: string, conditions?: list<string>}>  $steps
     */
    public static function ofSteps(array $steps, string $requestType): string
    {
        $shape = self::shape($steps);

        foreach ([self::DIRECT_MANAGER_ONLY, self::DIRECT_MANAGER_PROJECT_MANAGER, self::PROJECT_MANAGER_ONLY] as $mode) {
            if ($shape === self::shape(self::canonicalSteps($mode, $requestType) ?? [])) {
                return $mode;
            }
        }

        return self::CUSTOM;
    }

    /**
     * @param  list<array{source?: string, conditions?: list<string>}>  $steps
     * @return list<string>
     */
    private static function shape(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $conditions = array_values(array_map('strval', $step['conditions'] ?? [ApprovalStepCondition::ALWAYS]));
            sort($conditions);
            $out[] = ((string) ($step['source'] ?? '')).':'.implode('|', $conditions);
        }

        return $out;
    }

    /**
     * @return array{source: string, conditions: list<string>, allow_alternative: bool}
     */
    private static function step(string $source, string $condition, bool $allowAlternative = true): array
    {
        return ['source' => $source, 'conditions' => [$condition], 'allow_alternative' => $allowAlternative];
    }
}
