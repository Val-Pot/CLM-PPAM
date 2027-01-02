<?php
declare(strict_types=1);
namespace PPAM;

use InvalidArgumentException;

final class DomainException extends InvalidArgumentException {}

enum ContextType: string { case ROLE = 'ROLE_CONTEXT'; case PROJECT = 'PROJECT_PARTICIPANT'; case PARTICIPANT = 'PARTICIPANT'; }
enum AssignmentStatus: string { case ACTIVE = 'ACTIVE'; case WITHDRAWN = 'WITHDRAWN'; case INVALIDATED = 'INVALIDATED'; }
enum RequirementLevel: string { case MANDATORY = 'MANDATORY'; case CONTRACTUAL = 'CONTRACTUAL'; case PREFERRED = 'PREFERRED'; case OPTIONAL = 'OPTIONAL'; case INFORMATIONAL = 'INFORMATIONAL'; }
enum EvidenceState: string { case NOT_REQUIRED = 'NOT_REQUIRED'; case NOT_SUBMITTED = 'NOT_SUBMITTED'; case SUBMITTED = 'SUBMITTED'; case PENDING_REVIEW = 'PENDING_REVIEW'; case VERIFIED = 'VERIFIED'; case REJECTED = 'REJECTED'; }
enum PropertyOutcome: string { case MATCH = 'MATCH'; case MISMATCH = 'MISMATCH'; case NEGOTIABLE = 'NEGOTIABLE'; case UNKNOWN = 'UNKNOWN'; case UNVERIFIED = 'UNVERIFIED'; case EVIDENCE_REJECTED = 'EVIDENCE_REJECTED'; case CONFLICT = 'CONFLICT'; case NOT_APPLICABLE = 'NOT_APPLICABLE'; }
enum Eligibility: string { case ELIGIBLE = 'ELIGIBLE'; case INELIGIBLE = 'INELIGIBLE'; case PENDING = 'PENDING'; }
enum AgreementReadiness: string { case READY = 'READY'; case BLOCKED = 'BLOCKED'; case PENDING = 'PENDING'; }
enum GateConsequence: string { case PENDING = 'PENDING'; case FAIL = 'FAIL'; }
enum Comparator: string { case MIN = 'MIN'; case MAX = 'MAX'; case RANGE = 'RANGE'; case EXACT = 'EXACT'; case ANY_OF = 'ANY_OF'; case ALL_OF = 'ALL_OF'; }
enum DisclosurePurpose: string { case MATCHING = 'MATCHING'; case NEGOTIATION = 'NEGOTIATION'; }

final readonly class PropertyDefinition
{
    /** @param list<string> $allowedValues */
    public function __construct(
        public string $propertyId,
        public int $version,
        public string $code,
        public string $valueType,
        public string $cardinality = 'SINGLE',
        public array $allowedValues = [],
    ) {
        if ($propertyId === '' || $version < 1 || $code === '') throw new DomainException('Invalid property definition identity.');
        if (!in_array($valueType, ['DECIMAL', 'INTEGER', 'STRING', 'BOOLEAN', 'ENUM', 'SET'], true)) throw new DomainException("Unsupported P1 value type: {$valueType}");
        if (!in_array($cardinality, ['SINGLE', 'MULTIPLE'], true)) throw new DomainException('Invalid cardinality.');
        if ($valueType === 'SET' && $cardinality !== 'MULTIPLE') throw new DomainException('SET properties must have MULTIPLE cardinality.');
        if (count($allowedValues) !== count(array_unique($allowedValues))) throw new DomainException('Property allowed values must be unique.');
    }
}

final readonly class PropertyAssignment
{
    public function __construct(
        public string $assignmentId,
        public int $revision,
        public string $participantId,
        public string $propertyId,
        public int $definitionVersion,
        public mixed $value,
        public ContextType $contextType,
        public string $contextId,
        public string $validFrom,
        public ?string $validUntil,
        public AssignmentStatus $status = AssignmentStatus::ACTIVE,
        public string $sourceType = 'PARTICIPANT_DECLARATION',
        public ?string $sourceReference = null,
        public string $declaredBy = 'participant',
        public string $declaredAt = '2026-01-01T00:00:00Z',
    ) {
        if ($assignmentId === '' || $revision < 1 || $participantId === '' || $propertyId === '' || $contextId === '') throw new DomainException('Invalid property assignment identity.');
        if ($validUntil !== null && new \DateTimeImmutable($validUntil) <= new \DateTimeImmutable($validFrom)) throw new DomainException('Assignment validity interval must be positive.');
    }

    public function appliesAt(string $instant): bool
    {
        return $this->status === AssignmentStatus::ACTIVE
            && new \DateTimeImmutable($this->validFrom) <= new \DateTimeImmutable($instant)
            && ($this->validUntil === null || new \DateTimeImmutable($instant) < new \DateTimeImmutable($this->validUntil));
    }
}

final readonly class ProfileSnapshot
{
    /** @param list<PropertyAssignment> $assignments */
    public function __construct(
        public string $profileId,
        public int $version,
        public ContextType $contextType,
        public string $participantId,
        public string $contextId,
        public array $assignments,
    ) {
        if ($profileId === '' || $version < 1 || $participantId === '' || $contextId === '' || !array_is_list($assignments)) throw new DomainException('Invalid profile snapshot.');
        $seen = [];
        foreach ($assignments as $assignment) {
            if (!$assignment instanceof PropertyAssignment) throw new DomainException('Profile assignments must be PropertyAssignment values.');
            if ($assignment->contextType !== $contextType || $assignment->contextId !== $contextId || $assignment->participantId !== $participantId) throw new DomainException('Assignment does not belong to its profile snapshot.');
            if (isset($seen[$assignment->assignmentId])) throw new DomainException('A profile snapshot may contain only one immutable revision per assignment ID.');
            $seen[$assignment->assignmentId] = true;
        }
    }
}

final readonly class RoleAssignment
{
    public function __construct(
        public string $roleAssignmentId,
        public string $projectId,
        public string $participantId,
        public string $roleTemplateId,
        public int $roleTemplateVersion,
    ) {
        if ($roleAssignmentId === '' || $projectId === '' || $participantId === '' || $roleTemplateId === '' || $roleTemplateVersion < 1) throw new DomainException('Invalid role assignment.');
    }
}

final readonly class RequirementProperty
{
    /** @param array<string, int|float|string|list<string>> $constraint */
    public function __construct(
        public PropertyDefinition $definition,
        public RequirementLevel $level,
        public Comparator $comparator,
        public array $constraint,
        public bool $evidenceRequired = false,
        public bool $negotiable = false,
        public GateConsequence $missingEligibility = GateConsequence::PENDING,
        public GateConsequence $unverifiedEligibility = GateConsequence::PENDING,
        public GateConsequence $rejectedEligibility = GateConsequence::PENDING,
        bool $allowLegacyNumericBounds = false,
    ) {
        $validNumericBound = static fn(mixed $bound): bool => $allowLegacyNumericBounds
            ? DecimalExact::isSupportedLegacy($bound)
            : DecimalExact::isSupported($bound);
        if ($level === RequirementLevel::MANDATORY && $negotiable) throw new DomainException('MANDATORY requirements cannot be negotiable in P1.');
        if ($comparator === Comparator::ANY_OF || $comparator === Comparator::ALL_OF) {
            if ($definition->valueType !== 'SET' || !isset($constraint['values']) || !is_array($constraint['values'])) throw new DomainException('Set comparators require a SET definition and constraint.values.');
        }
        if (in_array($comparator, [Comparator::MIN, Comparator::MAX, Comparator::RANGE], true) && !in_array($definition->valueType, ['DECIMAL', 'INTEGER'], true)) throw new DomainException('Numeric comparators require a numeric property definition.');
        if ($comparator === Comparator::MIN && !isset($constraint['min'])) throw new DomainException('MIN comparator requires min.');
        if ($comparator === Comparator::MAX && !isset($constraint['max'])) throw new DomainException('MAX comparator requires max.');
        if ($comparator === Comparator::RANGE && (!isset($constraint['min'], $constraint['max']) || !$validNumericBound($constraint['min']) || !$validNumericBound($constraint['max']) || DecimalExact::compare($constraint['min'], $constraint['max']) > 0)) throw new DomainException('RANGE comparator requires exact supported decimal bounds.');
        if ($comparator === Comparator::EXACT && !array_key_exists('value', $constraint)) throw new DomainException('EXACT comparator requires value.');
        if ($comparator === Comparator::EXACT && $definition->valueType === 'INTEGER' && !is_int($constraint['value'])) throw new DomainException('INTEGER EXACT constraints must be integers before evaluation and persistence.');
        if ($comparator === Comparator::EXACT && $definition->valueType === 'SET' && (!is_array($constraint['value']) || !array_is_list($constraint['value']) || count($constraint['value']) !== count(array_unique($constraint['value'])) || array_reduce($constraint['value'], static fn(bool $ok, mixed $item): bool => $ok && is_string($item), true) === false)) throw new DomainException('SET EXACT constraints must be unique lists of strings.');
        foreach (['min', 'max'] as $bound) if (isset($constraint[$bound]) && !$validNumericBound($constraint[$bound])) throw new DomainException('Numeric comparator bounds must use exact supported decimal notation.');
        if (($comparator === Comparator::ANY_OF || $comparator === Comparator::ALL_OF) && array_diff($constraint['values'], $definition->allowedValues) !== [] && $definition->allowedValues !== []) throw new DomainException('Set requirement contains values outside the property definition.');
    }
}

final readonly class RequirementProfile
{
    /** @param list<RequirementProperty> $properties */
    public function __construct(
        public string $profileId,
        public int $version,
        public string $projectId,
        public string $roleTemplateId,
        public int $roleTemplateVersion,
        public array $properties,
    ) {
        if ($profileId === '' || $version < 1 || $projectId === '' || $roleTemplateId === '' || $roleTemplateVersion < 1 || $properties === [] || !array_is_list($properties)) throw new DomainException('Invalid requirement profile.');
        $seen = [];
        foreach ($properties as $property) {
            if (!$property instanceof RequirementProperty) throw new DomainException('Requirement properties have an invalid type.');
            $id = $property->definition->propertyId;
            if (isset($seen[$id])) throw new DomainException("Duplicate requirement property: {$id}");
            $seen[$id] = true;
        }
    }
}

final readonly class DisclosureGrant
{
    /** @param list<string> $propertyIds @param list<DisclosurePurpose> $purposes */
    public function __construct(
        public string $grantId,
        public int $revision,
        public string $participantId,
        public string $projectId,
        public ?string $roleAssignmentId,
        public array $propertyIds,
        public array $purposes,
        public string $validFrom,
        public ?string $validUntil,
        public string $grantor,
        public ?string $revokedAt = null,
    ) {
        if ($grantId === '' || $revision < 1 || $participantId === '' || $projectId === '' || $grantor === '' || !array_is_list($propertyIds) || !array_is_list($purposes)) throw new DomainException('Invalid disclosure grant.');
        foreach ($purposes as $purpose) if (!$purpose instanceof DisclosurePurpose) throw new DomainException('Disclosure purposes must use the defined purpose vocabulary.');
        if (count($propertyIds) !== count(array_unique($propertyIds))) throw new DomainException('Disclosure grant property IDs must be unique.');
        if ($validUntil !== null && new \DateTimeImmutable($validUntil) <= new \DateTimeImmutable($validFrom)) throw new DomainException('Disclosure grant validity interval must be positive.');
        if ($revokedAt !== null && new \DateTimeImmutable($revokedAt) < new \DateTimeImmutable($validFrom)) throw new DomainException('Disclosure grant cannot be revoked before it becomes valid.');
    }

    public function permits(RoleAssignment $role, string $propertyId, string $evaluationInstant, string $runCreatedAt): bool
    {
        return $this->permitsPurpose($role, $propertyId, DisclosurePurpose::MATCHING, $evaluationInstant, $runCreatedAt);
    }

    public function permitsPurpose(
        RoleAssignment $role,
        string $propertyId,
        DisclosurePurpose $purpose,
        string $evaluationInstant,
        string $runCreatedAt,
    ): bool {
        return $this->participantId === $role->participantId
            && $this->projectId === $role->projectId
            && ($this->roleAssignmentId === null || $this->roleAssignmentId === $role->roleAssignmentId)
            && in_array($propertyId, $this->propertyIds, true)
            && in_array($purpose, $this->purposes, true)
            && new \DateTimeImmutable($this->validFrom) <= new \DateTimeImmutable($evaluationInstant)
            && ($this->validUntil === null || new \DateTimeImmutable($evaluationInstant) < new \DateTimeImmutable($this->validUntil))
            && ($this->revokedAt === null || new \DateTimeImmutable($runCreatedAt) < new \DateTimeImmutable($this->revokedAt));
    }
}

final readonly class EvidenceRecord
{
    public function __construct(
        public string $evidenceId,
        public int $revision,
        public string $assignmentId,
        public int $assignmentRevision,
        public string $propertyId,
        public EvidenceState $state,
        public ?string $immutableReference,
        public ?string $contentHash,
        public string $submittedBy,
        public ?string $submittedAt,
        public ?string $reviewedBy = null,
        public ?string $decisionAt = null,
        public ?string $reason = null,
        public ?string $verificationRuleVersion = null,
    ) {
        if ($evidenceId === '' || $revision < 1 || $assignmentId === '' || $assignmentRevision < 1 || $propertyId === '' || trim($submittedBy) === '') throw new DomainException('Invalid evidence record.');
        if ($state === EvidenceState::NOT_SUBMITTED && $submittedAt !== null) throw new DomainException('NOT_SUBMITTED evidence cannot have a submission timestamp.');
        if (in_array($state, [EvidenceState::SUBMITTED, EvidenceState::PENDING_REVIEW, EvidenceState::VERIFIED, EvidenceState::REJECTED], true) && $submittedAt === null) throw new DomainException('Submitted evidence requires a submission timestamp.');
        if ($state === EvidenceState::VERIFIED || $state === EvidenceState::REJECTED) {
            if ($reviewedBy === null || $decisionAt === null) throw new DomainException('A final evidence decision requires reviewer and decision timestamp.');
            if (hash_equals(trim($submittedBy), trim($reviewedBy))) throw new DomainException('Evidence submitter cannot review or decide their own evidence.');
        }
        if ($state === EvidenceState::REJECTED && ($reason === null || trim($reason) === '')) throw new DomainException('Rejected evidence requires a reason.');
        if ($state !== EvidenceState::NOT_SUBMITTED && $state !== EvidenceState::NOT_REQUIRED && ($immutableReference === null || $contentHash === null)) throw new DomainException('Submitted evidence must have an immutable reference and content hash.');
        if ($contentHash !== null && preg_match('/^[a-f0-9]{64}$/i', $contentHash) !== 1) throw new DomainException('Evidence content hash must be a SHA-256 hex digest.');
        if ($submittedAt !== null && $decisionAt !== null && new \DateTimeImmutable($decisionAt) < new \DateTimeImmutable($submittedAt)) throw new DomainException('Evidence decision cannot precede submission.');
    }
}

final readonly class DisclosureSnapshot
{
    /** @param list<DisclosureGrant> $grants */
    public function __construct(public string $snapshotId, public array $grants)
    {
        if ($snapshotId === '' || !array_is_list($grants)) throw new DomainException('Disclosure snapshot ID and grant list are required.');
        $seen = [];
        foreach ($grants as $grant) {
            if (!$grant instanceof DisclosureGrant) throw new DomainException('Invalid disclosure snapshot entry.');
            $key = $grant->grantId;
            if (isset($seen[$key])) throw new DomainException('A disclosure snapshot may contain only one revision per grant ID.');
            $seen[$key] = true;
        }
    }
}

final readonly class ProfileProjection
{
    /** @param list<PropertyAssignment> $assignments @param array<string, array{id:string,version:int}> $profileRefs @param list<array{id:string,revision:int}> $grantRefs */
    public function __construct(
        public string $participantId,
        public string $projectId,
        public string $roleAssignmentId,
        public array $assignments,
        public array $profileRefs,
        public array $grantRefs,
    ) {
        if (!array_is_list($assignments) || !array_is_list($grantRefs)) throw new DomainException('Projected assignments and grant references must be lists.');
        $seen = [];
        foreach ($assignments as $assignment) {
            if (!$assignment instanceof PropertyAssignment) throw new DomainException('Invalid projected assignment.');
            $key = $assignment->assignmentId;
            if (isset($seen[$key])) throw new DomainException('Authorized projection may contain only one revision per assignment ID.');
            $seen[$key] = true;
        }
    }
}

final readonly class MatchingInput
{
    /** @param list<EvidenceRecord> $evidenceRecords */
    public function __construct(
        public string $runId,
        public string $createdAt,
        public string $evaluationInstant,
        public RequirementProfile $requirements,
        public RoleAssignment $roleAssignment,
        public ProfileProjection $projection,
        public DisclosureSnapshot $disclosureSnapshot,
        public array $evidenceRecords,
        public string $matchingRuleSetVersion = 'P1.1',
    ) {
        if ($runId === '' || $createdAt === '' || $evaluationInstant === '' || $matchingRuleSetVersion === '') throw new DomainException('Matching input metadata is required.');
        new \DateTimeImmutable($createdAt);
        new \DateTimeImmutable($evaluationInstant);
        if (!array_is_list($evidenceRecords)) throw new DomainException('Evidence records must be a list.');
        foreach ($evidenceRecords as $record) if (!$record instanceof EvidenceRecord) throw new DomainException('Invalid evidence snapshot entry.');
        if ($requirements->projectId !== $roleAssignment->projectId || $requirements->roleTemplateId !== $roleAssignment->roleTemplateId || $requirements->roleTemplateVersion !== $roleAssignment->roleTemplateVersion) throw new DomainException('Requirement profile does not match the role assignment.');
        if ($projection->participantId !== $roleAssignment->participantId || $projection->projectId !== $roleAssignment->projectId || $projection->roleAssignmentId !== $roleAssignment->roleAssignmentId) throw new DomainException('Profile projection does not match the role assignment.');
        $expectedContexts = [
            ContextType::ROLE->value => $roleAssignment->roleAssignmentId,
            ContextType::PROJECT->value => $roleAssignment->projectId,
            ContextType::PARTICIPANT->value => $roleAssignment->participantId,
        ];
        $projectedAssignments = [];
        $requestedIds = array_map(static fn(RequirementProperty $property): string => $property->definition->propertyId, $requirements->properties);
        foreach ($projection->assignments as $assignment) {
            if (!in_array($assignment->propertyId, $requestedIds, true)) throw new DomainException('Projection contains a property not requested by the requirement profile.');
            if ($assignment->participantId !== $roleAssignment->participantId || ($expectedContexts[$assignment->contextType->value] ?? null) !== $assignment->contextId) throw new DomainException('Projected assignment is outside the role assignment scope.');
            $permitted = false;
            foreach ($disclosureSnapshot->grants as $grant) if ($grant->permits($roleAssignment, $assignment->propertyId, $evaluationInstant, $createdAt)) { $permitted = true; break; }
            if (!$permitted) throw new DomainException('Undisclosed assignment cannot enter the matching engine projection.');
            $projectedAssignments[$assignment->assignmentId . ':' . $assignment->revision] = $assignment;
        }
        $requirementsById = [];
        foreach ($requirements->properties as $property) $requirementsById[$property->definition->propertyId] = $property;
        foreach ($evidenceRecords as $record) {
            $assignment = $projectedAssignments[$record->assignmentId . ':' . $record->assignmentRevision] ?? null;
            if ($assignment === null || $assignment->propertyId !== $record->propertyId) throw new DomainException('Evidence snapshot contains an item outside the authorized assignment projection.');
            if (in_array($record->state, [EvidenceState::VERIFIED, EvidenceState::REJECTED], true)
                && $record->reviewedBy !== null
                && hash_equals($assignment->participantId, trim($record->reviewedBy))) {
                throw new DomainException('The participant whose property is evidenced cannot review or decide that evidence, even when another actor submitted it.');
            }
            $policy = $requirementsById[$record->propertyId] ?? null;
            if ($policy === null || !$policy->evidenceRequired || $record->state === EvidenceState::NOT_REQUIRED) throw new DomainException('Evidence snapshot contains a record not permitted by the effective evidence policy.');
        }
        $expectedGrantRefs = [];
        foreach ($disclosureSnapshot->grants as $grant) {
            foreach ($requestedIds as $propertyId) {
                if ($grant->permits($roleAssignment, $propertyId, $evaluationInstant, $createdAt)) {
                    $expectedGrantRefs[$grant->grantId . ':' . $grant->revision] = ['id' => $grant->grantId, 'revision' => $grant->revision];
                    break;
                }
            }
        }
        $expectedGrantRefs = array_values($expectedGrantRefs);
        $actualGrantRefs = $projection->grantRefs;
        $sortGrantRefs = static function (array &$refs): void {
            usort($refs, static fn(array $a, array $b): int =>
                strcmp((string) $a['id'], (string) $b['id']) ?: ((int) $a['revision'] <=> (int) $b['revision'])
            );
        };
        $sortGrantRefs($expectedGrantRefs);
        $sortGrantRefs($actualGrantRefs);
        if ($expectedGrantRefs !== $actualGrantRefs) throw new DomainException('Profile projection disclosure-grant references do not match the pinned disclosure snapshot.');
    }
}

final class DecimalExact
{
    public static function isSupported(mixed $value): bool
    {
        if (is_int($value)) return true;
        if (is_float($value)) return is_finite($value) && abs($value) <= 9007199254740991;
        if (!is_string($value) || strlen($value) > 256
            || preg_match('/^-?(?:0|[1-9][0-9]*)(?:\\.[0-9]+)?(?:[eE][+-]?[0-9]{1,3})?$/D', $value) !== 1) {
            return false;
        }
        if (preg_match('/[eE]([+-]?[0-9]+)$/D', $value, $match) === 1
            && abs((int) $match[1]) > 256) {
            return false;
        }
        return true;
    }

    /** Historical persisted bounds accepted by earlier PPAM releases; never use for new writes. */
    public static function isSupportedLegacy(mixed $value): bool
    {
        if (self::isSupported($value)) return true;
        if (!is_string($value) || strlen($value) > 256) return false;
        // Earlier releases persisted numeric strings accepted by PHP is_numeric(),
        // including surrounding ASCII whitespace and exponent spellings with
        // leading zeroes. Accept those forms only while reading legacy snapshots.
        $legacy = trim($value);
        if ($legacy === '' || preg_match('/^[+-]?(?:(?:[0-9]+(?:\\.[0-9]*)?)|(?:\\.[0-9]+))(?:[eE][+-]?[0-9]+)?$/D', $legacy) !== 1) return false;
        if (preg_match('/[eE]([+-]?[0-9]+)$/D', $legacy, $match) === 1 && abs((int) $match[1]) > 256) return false;
        return true;
    }

    public static function equals(mixed $left, mixed $right): bool
    {
        if (!self::isSupportedLegacy($left) || !self::isSupportedLegacy($right)) return false;
        return self::canonical(self::normalizeLegacy($left)) === self::canonical(self::normalizeLegacy($right));
    }

    public static function compare(mixed $left, mixed $right): int
    {
        if (!self::isSupportedLegacy($left) || !self::isSupportedLegacy($right)) {
            throw new DomainException('DECIMAL value is outside the exact supported representation.');
        }
        $a = self::parts(self::canonical(self::normalizeLegacy($left)));
        $b = self::parts(self::canonical(self::normalizeLegacy($right)));
        if ($a[0] !== $b[0]) return $a[0] <=> $b[0];
        if ($a[0] === 0) return 0;
        $cmp = strlen($a[1]) <=> strlen($b[1]);
        if ($cmp === 0) $cmp = strcmp($a[1], $b[1]) <=> 0;
        if ($cmp === 0) {
            $scale = max(strlen($a[2]), strlen($b[2]));
            $cmp = strcmp(str_pad($a[2], $scale, '0'), str_pad($b[2], $scale, '0')) <=> 0;
        }
        return $a[0] < 0 ? -$cmp : $cmp;
    }

    private static function canonical(int|float|string $value): string
    {
        if (is_int($value)) $raw = (string) $value;
        elseif (is_float($value)) $raw = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        else $raw = $value;
        $raw = self::expandScientificNotation($raw);
        $sign = '';
        if (str_starts_with($raw, '-')) { $sign = '-'; $raw = substr($raw, 1); }
        $parts = explode('.', $raw, 2);
        $whole = ltrim($parts[0], '0');
        $fraction = rtrim($parts[1] ?? '', '0');
        if ($whole === '') $whole = '0';
        if ($whole === '0' && $fraction === '') return '0';
        return $sign . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }

    private static function normalizeLegacy(int|float|string $value): int|float|string
    {
        if (!is_string($value)) return $value;
        $raw = trim($value);
        $sign = '';
        if (str_starts_with($raw, '+')) $raw = substr($raw, 1);
        if (preg_match('/^(-?)([0-9]*)(?:\\.([0-9]*))?([eE][+-]?[0-9]+)?$/D', $raw, $match) !== 1) return $value;
        $sign = $match[1];
        $whole = ltrim($match[2], '0');
        if ($whole === '') $whole = '0';
        $hasDecimalPoint = str_contains($raw, '.');
        $fraction = $match[3] ?? '';
        if ($hasDecimalPoint && $fraction === '') $fraction = '0';
        return $sign . $whole . ($hasDecimalPoint ? '.' . $fraction : '') . ($match[4] ?? '');
    }

    private static function expandScientificNotation(string $raw): string
    {
        if (stripos($raw, 'e') === false) return $raw;
        if (preg_match('/^(-?)([0-9]+)(?:\\.([0-9]+))?[eE]([+-]?[0-9]+)$/D', $raw, $match) !== 1) {
            throw new DomainException('DECIMAL scientific notation is invalid.');
        }
        $sign = $match[1];
        $integer = $match[2];
        $fraction = $match[3] ?? '';
        $digits = $integer . $fraction;
        $decimalPosition = strlen($integer) + (int) $match[4];
        if ($decimalPosition <= 0) {
            return $sign . '0.' . str_repeat('0', -$decimalPosition) . $digits;
        }
        if ($decimalPosition >= strlen($digits)) {
            return $sign . $digits . str_repeat('0', $decimalPosition - strlen($digits));
        }
        return $sign . substr($digits, 0, $decimalPosition) . '.' . substr($digits, $decimalPosition);
    }

    /** @return array{int,string,string} */
    private static function parts(string $value): array
    {
        $sign = str_starts_with($value, '-') ? -1 : 1;
        if ($sign < 0) $value = substr($value, 1);
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return [$value === '0' ? 0 : $sign, $whole, $fraction];
    }
}

final class CanonicalJson
{
    /**
     * Hash an already-materialized scalar/array DTO without reflecting over
     * domain objects. This is used at persistence boundaries where recursive
     * object normalization is unnecessary and can traverse runtime internals.
     */
    public static function hashArray(array $value): string
    {
        $normalize = static function (mixed $item, ?string $key = null) use (&$normalize): mixed {
            if (is_array($item)) {
                if (array_is_list($item)) {
                    if (in_array($key, ['value', 'values'], true)
                        && array_reduce($item, static fn(bool $ok, mixed $entry): bool => $ok && is_string($entry), true)) {
                        sort($item, SORT_STRING);
                    }
                    return array_map(static fn(mixed $entry): mixed => $normalize($entry), $item);
                }
                $result = [];
                foreach ($item as $childKey => $child) $result[$childKey] = $normalize($child, (string) $childKey);
                ksort($result);
                return $result;
            }
            if (is_object($item) || is_resource($item)) {
                throw new DomainException('Canonical array hash accepts scalar and array values only.');
            }
            if (is_float($item) && is_finite($item) && floor($item) === $item) {
                if (abs($item) > 9007199254740991) {
                    throw new DomainException('Float integer exceeds the exact JSON integer range.');
                }
                return (int) $item;
            }
            return $item;
        };
        return hash('sha256', json_encode(
            $normalize($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * Canonically encode an already-materialized scalar/array DTO.
     * This avoids object reflection and uses an explicit recursive closure for
     * large persistence payloads while preserving canonical array rules.
     *
     * @throws \\JsonException
     */
    public static function encodeArray(array $value): string
    {
        $normalize = static function (mixed $item, ?string $key = null) use (&$normalize): mixed {
            if (is_array($item)) {
                if (array_is_list($item)) {
                    if (in_array($key, ['value', 'values'], true)
                        && array_reduce($item, static fn(bool $ok, mixed $entry): bool => $ok && is_string($entry), true)) {
                        sort($item, SORT_STRING);
                    }
                    return array_map(static fn(mixed $entry): mixed => $normalize($entry), $item);
                }
                $result = [];
                foreach ($item as $childKey => $child) $result[$childKey] = $normalize($child, (string) $childKey);
                ksort($result);
                return $result;
            }
            if (is_object($item) || is_resource($item)) {
                throw new DomainException('Canonical array encoding accepts scalar and array values only.');
            }
            if (is_float($item) && is_finite($item) && floor($item) === $item) {
                if (abs($item) > 9007199254740991) {
                    throw new DomainException('Float integer exceeds the exact JSON integer range.');
                }
                return (int) $item;
            }
            return $item;
        };
        return json_encode(
            $normalize($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /** @throws \JsonException */
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /** Historical hash profile: canonical object keys, but preserve SET list order. */
    public static function hashLegacy(mixed $value): string
    {
        return hash('sha256', json_encode(
            self::normalizeLegacy($value),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    private static function normalizeLegacy(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) return $value->value;
        if ($value instanceof \DateTimeInterface) return $value->format(DATE_ATOM);
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            if (abs($value) > 9007199254740991) throw new DomainException('Float integer exceeds the exact JSON integer range.');
            return (int) $value;
        }
        if (is_object($value)) {
            $result = [];
            foreach ((new \ReflectionObject($value))->getProperties() as $property) {
                if (!$property->isStatic() && $property->isInitialized($value)) {
                    $result[$property->getName()] = self::normalizeLegacy($property->getValue($value));
                }
            }
            ksort($result);
            return $result;
        }
        if (is_array($value)) {
            if (array_is_list($value)) return array_map(self::normalizeLegacy(...), $value);
            $result = [];
            foreach ($value as $key => $item) $result[$key] = self::normalizeLegacy($item);
            ksort($result);
            return $result;
        }
        return $value;
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) return $value->value;
        if ($value instanceof \DateTimeInterface) return $value->format(DATE_ATOM);
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            if (abs($value) > 9007199254740991) throw new DomainException('Float integer exceeds the exact JSON integer range.');
            return (int) $value;
        }
        if (is_object($value)) {
            $result = [];
            foreach ((new \ReflectionObject($value))->getProperties() as $property) {
                if (!$property->isStatic() && $property->isInitialized($value)) {
                    $normalized = self::normalize($property->getValue($value));
                    if ($property->getName() === 'value' && is_array($normalized) && array_is_list($normalized) && array_reduce($normalized, static fn(bool $ok, mixed $item): bool => $ok && is_string($item), true)) sort($normalized, SORT_STRING);
                    $result[$property->getName()] = $normalized;
                }
            }
            ksort($result);
            return $result;
        }
        if (is_array($value)) {
            if (array_is_list($value)) return array_map(self::normalize(...), $value);
            $result = [];
            foreach ($value as $key => $item) {
                if (in_array($key, ['value', 'values'], true) && is_array($item) && array_is_list($item) && array_reduce($item, static fn(bool $ok, mixed $entry): bool => $ok && is_string($entry), true)) sort($item, SORT_STRING);
                $result[$key] = self::normalize($item);
            }
            ksort($result);
            return $result;
        }
        return $value;
    }
}

final readonly class Resolution
{
    /** @param list<array<string, string|int>> $auditTrace */
    public function __construct(public ?PropertyAssignment $assignment, public PropertyOutcome $outcome, public array $auditTrace) {}
}

final class DisclosureProjector
{
    /** @param list<ProfileSnapshot> $profiles @param list<string> $requestedPropertyIds */
    public function project(RoleAssignment $role, array $profiles, DisclosureSnapshot $disclosure, array $requestedPropertyIds, string $evaluationInstant, string $runCreatedAt): ProfileProjection
    {
        $expected = [
            ContextType::ROLE->value => $role->roleAssignmentId,
            ContextType::PROJECT->value => $role->projectId,
            ContextType::PARTICIPANT->value => $role->participantId,
        ];
        $profileRefs = [];
        $assignments = [];
        $grantRefs = [];
        foreach ($profiles as $profile) {
            if (!$profile instanceof ProfileSnapshot) throw new DomainException('Invalid profile supplied to disclosure projector.');
            $key = $profile->contextType->value;
            if (!isset($expected[$key]) || $profile->participantId !== $role->participantId || $profile->contextId !== $expected[$key]) throw new DomainException('Profile snapshot is outside the candidate/project/role scope.');
            if (isset($profileRefs[$key])) throw new DomainException("More than one profile snapshot supplied for context {$key}.");
            $profileRefs[$key] = ['id' => $profile->profileId, 'version' => $profile->version];
        }
        foreach ($requestedPropertyIds as $propertyId) {
            $validGrants = array_values(array_filter($disclosure->grants, static fn(DisclosureGrant $grant): bool => $grant->permits($role, $propertyId, $evaluationInstant, $runCreatedAt)));
            if ($validGrants === []) continue;
            foreach ($validGrants as $grant) $grantRefs[$grant->grantId . ':' . $grant->revision] = ['id' => $grant->grantId, 'revision' => $grant->revision];
            foreach ($profiles as $profile) foreach ($profile->assignments as $assignment) if ($assignment->propertyId === $propertyId) $assignments[] = $assignment;
        }
        usort($assignments, static fn(PropertyAssignment $a, PropertyAssignment $b): int => [$a->contextType->value, $a->propertyId, $a->assignmentId, $a->revision] <=> [$b->contextType->value, $b->propertyId, $b->assignmentId, $b->revision]);
        ksort($profileRefs);
        ksort($grantRefs);
        return new ProfileProjection($role->participantId, $role->projectId, $role->roleAssignmentId, $assignments, $profileRefs, array_values($grantRefs));
    }
}

final class ProfileResolver
{
    public function resolve(string $propertyId, MatchingInput $input): Resolution
    {
        $role = $input->roleAssignment;
        $contexts = [
            [ContextType::ROLE, $role->roleAssignmentId],
            [ContextType::PROJECT, $role->projectId],
            [ContextType::PARTICIPANT, $role->participantId],
        ];
        $trace = [];
        $selected = null;
        foreach ($contexts as [$contextType, $contextId]) {
            $candidates = [];
            foreach ($input->projection->assignments as $assignment) {
                if ($assignment->propertyId !== $propertyId || $assignment->contextType !== $contextType || $assignment->contextId !== $contextId || $assignment->participantId !== $role->participantId) continue;
                if (!$assignment->appliesAt($input->evaluationInstant)) {
                    $trace[] = ['assignmentId' => $assignment->assignmentId, 'revision' => $assignment->revision, 'context' => $contextType->value, 'disposition' => $assignment->status === AssignmentStatus::ACTIVE ? 'OUTSIDE_VALIDITY' : $assignment->status->value];
                    continue;
                }
                $candidates[] = $assignment;
            }
            if ($selected !== null) {
                foreach ($candidates as $candidate) $trace[] = ['assignmentId' => $candidate->assignmentId, 'revision' => $candidate->revision, 'context' => $contextType->value, 'disposition' => 'OVERRIDDEN'];
                continue;
            }
            if (count($candidates) > 1) {
                foreach ($candidates as $candidate) $trace[] = ['assignmentId' => $candidate->assignmentId, 'revision' => $candidate->revision, 'context' => $contextType->value, 'disposition' => 'CONFLICT'];
                return new Resolution(null, PropertyOutcome::CONFLICT, $trace);
            }
            if (count($candidates) === 1) {
                $selected = $candidates[0];
                $trace[] = ['assignmentId' => $selected->assignmentId, 'revision' => $selected->revision, 'context' => $contextType->value, 'disposition' => 'SELECTED'];
            }
        }
        if ($selected !== null) return new Resolution($selected, PropertyOutcome::MATCH, $trace);
        return new Resolution(null, PropertyOutcome::UNKNOWN, $trace);
    }
}

final readonly class PropertyMatchResult implements \JsonSerializable
{
    /** @param list<string> $reasonCodes @param array<string, mixed> $provenance */
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public int $definitionVersion,
        public RequirementLevel $requirementLevel,
        public PropertyOutcome $outcome,
        public mixed $resolvedValue,
        public string $valueState,
        public EvidenceState $evidenceState,
        public ?PropertyOutcome $claimComparison,
        public ?string $eligibilityImpact,
        public ?string $readinessImpact,
        public array $reasonCodes,
        public string $explanation,
        public array $provenance,
        private ?array $evidenceDecision,
    ) {}

    /** Internal composer access; deliberately excluded from project-facing JSON. */
    public function evidenceProvenance(): ?array
    {
        if ($this->evidenceDecision === null) return null;
        return [
            'evidenceId' => $this->evidenceDecision['evidenceId'] ?? null,
            'revision' => $this->evidenceDecision['revision'] ?? null,
            'assignmentId' => $this->evidenceDecision['assignmentId'] ?? null,
            'assignmentRevision' => $this->evidenceDecision['assignmentRevision'] ?? null,
            'state' => $this->evidenceDecision['state'] ?? null,
            'contentHash' => $this->evidenceDecision['contentHash'] ?? null,
            'verificationRuleVersion' => $this->evidenceDecision['verificationRuleVersion'] ?? null,
            'reviewedBy' => $this->evidenceDecision['reviewedBy'] ?? null,
            'decisionAt' => $this->evidenceDecision['decisionAt'] ?? null,
            'reason' => $this->evidenceDecision['reason'] ?? null,
        ];
    }

    public function jsonSerialize(): array { return $this->toArray(); }

    public function toArray(): array
    {
        return [
            'propertyId' => $this->propertyId,
            'propertyCode' => $this->propertyCode,
            'definitionVersion' => $this->definitionVersion,
            'requirementLevel' => $this->requirementLevel->value,
            'outcome' => $this->outcome->value,
            'resolvedValue' => $this->resolvedValue,
            'valueState' => $this->valueState,
            'evidenceState' => $this->evidenceState->value,
            'claimComparison' => $this->claimComparison?->value,
            'eligibilityImpact' => $this->eligibilityImpact,
            'readinessImpact' => $this->readinessImpact,
            'reasonCodes' => $this->reasonCodes,
            'explanation' => $this->explanation,
            'provenance' => $this->provenance,
        ];
    }
}

final readonly class MatchingResult implements \JsonSerializable
{
    /** @param list<PropertyMatchResult> $properties @param list<array<string, string|int>> $auditTrace */
    public function __construct(
        public string $runId,
        public string $createdAt,
        public string $evaluationInstant,
        public string $inputSnapshotHash,
        public string $matchingRuleSetVersion,
        public Eligibility $eligibility,
        public AgreementReadiness $agreementReadiness,
        public array $properties,
        public array $auditTrace,
        public array $inputRefs,
    ) {}

    /** Project-facing serialization deliberately excludes internal resolver audit trace. */
    public function jsonSerialize(): array { return $this->toArray(); }

    public function toArray(): array
    {
        return [
            'runId' => $this->runId,
            'createdAt' => $this->createdAt,
            'evaluationInstant' => $this->evaluationInstant,
            'inputSnapshotHash' => $this->inputSnapshotHash,
            'matchingRuleSetVersion' => $this->matchingRuleSetVersion,
            'eligibility' => $this->eligibility->value,
            'agreementReadiness' => $this->agreementReadiness->value,
            'inputRefs' => $this->inputRefs,
            'properties' => array_map(static fn(PropertyMatchResult $property): array => $property->toArray(), $this->properties),
        ];
    }
}


enum MissingScoreTreatment: string { case EXCLUDE = 'EXCLUDE'; case SCORE = 'SCORE'; }
enum RankingStatus: string { case RANKED = 'RANKED'; case BELOW_MINIMUM_COVERAGE = 'BELOW_MINIMUM_COVERAGE'; case NOT_ELIGIBLE = 'NOT_ELIGIBLE'; case PENDING = 'PENDING'; case NO_SCOREABLE_PROPERTIES = 'NO_SCOREABLE_PROPERTIES'; }

final readonly class PropertyScoreRule
{
    public function __construct(
        public string $propertyId,
        public int $weight,
        public int $matchScoreBasisPoints,
        public int $mismatchScoreBasisPoints,
        public MissingScoreTreatment $missingTreatment,
        public ?int $missingScoreBasisPoints = null,
    ) {
        if ($propertyId === '' || $weight < 1 || $weight > 1_000_000) throw new DomainException('Invalid property scoring identity or weight.');
        foreach ([$matchScoreBasisPoints, $mismatchScoreBasisPoints] as $score) if ($score < 0 || $score > 10_000) throw new DomainException('Property scores must be between 0 and 10000 basis points.');
        if ($missingTreatment === MissingScoreTreatment::EXCLUDE && $missingScoreBasisPoints !== null) throw new DomainException('EXCLUDE missing treatment must not define a missing score.');
        if ($missingTreatment === MissingScoreTreatment::SCORE && ($missingScoreBasisPoints === null || $missingScoreBasisPoints < 0 || $missingScoreBasisPoints > 10_000)) throw new DomainException('SCORE missing treatment requires a score between 0 and 10000 basis points.');
    }
}

final readonly class RankingProfile
{
    /** @param list<PropertyScoreRule> $rules */
    public function __construct(
        public string $profileId,
        public int $version,
        public string $requirementProfileId,
        public int $requirementProfileVersion,
        public array $rules,
        public int $minimumCoverageBasisPoints,
    ) {
        if ($profileId === '' || $version < 1 || $requirementProfileId === '' || $requirementProfileVersion < 1 || $rules === [] || count($rules) > 100 || !array_is_list($rules) || $minimumCoverageBasisPoints < 1 || $minimumCoverageBasisPoints > 10_000) throw new DomainException('Invalid ranking profile.');
        $seen = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof PropertyScoreRule) throw new DomainException('Ranking rules must be PropertyScoreRule values.');
            if (isset($seen[$rule->propertyId])) throw new DomainException('A ranking profile may define one score rule per property.');
            $seen[$rule->propertyId] = true;
        }
    }

    /**
     * Pilot policy: missing preferred values are scored as zero and never
     * removed from the denominator. This prevents selective non-disclosure
     * from increasing a candidate's normalized score.
     */
    public function assertPilotSafe(): void
    {
        foreach ($this->rules as $rule) {
            if ($rule->missingTreatment !== MissingScoreTreatment::SCORE || $rule->missingScoreBasisPoints !== 0) {
                throw new DomainException('Pilot ranking requires SCORE with a zero score for every missing preferred property.');
            }
        }
    }
}

final readonly class PropertyScoreContribution implements \JsonSerializable
{
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public PropertyOutcome $outcome,
        public int $weight,
        public ?int $scoreBasisPoints,
        public bool $included,
        public string $treatment,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'propertyId' => $this->propertyId,
            'propertyCode' => $this->propertyCode,
            'outcome' => $this->outcome->value,
            'weight' => $this->weight,
            'scoreBasisPoints' => $this->scoreBasisPoints,
            'included' => $this->included,
            'treatment' => $this->treatment,
        ];
    }
}

final readonly class RankedCandidate implements \JsonSerializable
{
    /** @param list<PropertyScoreContribution> $contributions */
    public function __construct(
        public string $participantId,
        public string $matchingRunId,
        public string $matchingInputSnapshotHash,
        public string $matchingRuleSetVersion,
        public RankingStatus $status,
        public Eligibility $eligibility,
        public ?int $rank,
        public ?int $scoreBasisPoints,
        public int $coverageBasisPoints,
        public int $appliedWeight,
        public int $configuredWeight,
        public array $contributions,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'participantId' => $this->participantId,
            'matchingRunId' => $this->matchingRunId,
            'matchingInputSnapshotHash' => $this->matchingInputSnapshotHash,
            'matchingRuleSetVersion' => $this->matchingRuleSetVersion,
            'status' => $this->status->value,
            'eligibility' => $this->eligibility->value,
            'rank' => $this->rank,
            'scoreBasisPoints' => $this->scoreBasisPoints,
            'coverageBasisPoints' => $this->coverageBasisPoints,
            'appliedWeight' => $this->appliedWeight,
            'configuredWeight' => $this->configuredWeight,
            'contributions' => $this->contributions,
        ];
    }
}

final readonly class RankingRunResult implements \JsonSerializable
{
    /** @param list<RankedCandidate> $candidates */
    public function __construct(
        public string $runId,
        public string $createdAt,
        public string $evaluationInstant,
        public string $rankingProfileId,
        public int $rankingProfileVersion,
        public string $requirementProfileId,
        public int $requirementProfileVersion,
        public string $inputSnapshotHash,
        public array $candidates,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'runId' => $this->runId,
            'createdAt' => $this->createdAt,
            'evaluationInstant' => $this->evaluationInstant,
            'rankingProfileId' => $this->rankingProfileId,
            'rankingProfileVersion' => $this->rankingProfileVersion,
            'requirementProfileId' => $this->requirementProfileId,
            'requirementProfileVersion' => $this->requirementProfileVersion,
            'inputSnapshotHash' => $this->inputSnapshotHash,
            'candidates' => $this->candidates,
        ];
    }
}

final class RankingEngine
{
    /**
     * @param array<string, MatchingResult> $candidateResults keyed by participant ID
     */
    public function rankPilot(string $runId, string $createdAt, RankingProfile $profile, array $candidateResults): RankingRunResult
    {
        $profile->assertPilotSafe();
        return $this->rank($runId, $createdAt, $profile, $candidateResults);
    }

    public function rank(string $runId, string $createdAt, RankingProfile $profile, array $candidateResults): RankingRunResult
    {
        $diagnostic = static function (string $stage): void {
        };
        if ($runId === '' || $createdAt === '' || $candidateResults === []) throw new DomainException('Ranking run metadata and candidate results are required.');
        new \DateTimeImmutable($createdAt);
        $seenRoleAssignments = [];
        $matchingRuleSetVersion = null;
        $requirementProfileHash = null;
        $matchingEvaluationInstant = null;
        $matchingCreatedAt = null;
        $seenParticipants = [];
        foreach ($candidateResults as $participantKey => $result) {
            if (!$result instanceof MatchingResult) throw new DomainException('Candidate results must be MatchingResult values keyed by participant ID.');
            // PHP casts canonical numeric-string keys (for example "42") to integers.
            $participantId = is_int($participantKey) ? (string) $participantKey : $participantKey;
            if (!is_string($participantId) || trim($participantId) === '') throw new DomainException('Candidate participant ID must be a non-empty string.');
            if (($result->inputRefs['participantId'] ?? null) !== $participantId) throw new DomainException('Candidate result key does not match the participant pinned in its matching snapshot.');
            $participantIdentity = 'participant:' . $participantId;
            if (isset($seenParticipants[$participantIdentity])) throw new DomainException('Ranking run must contain one result per distinct participant.');
            $seenParticipants[$participantIdentity] = true;
            $roleAssignmentId = $result->inputRefs['roleAssignmentId'] ?? null;
            if (!is_string($roleAssignmentId) || $roleAssignmentId === '' || isset($seenRoleAssignments[$roleAssignmentId])) throw new DomainException('Ranking run must contain one result per distinct role assignment.');
            $seenRoleAssignments[$roleAssignmentId] = true;
            if ($matchingRuleSetVersion === null) $matchingRuleSetVersion = $result->matchingRuleSetVersion;
            elseif ($matchingRuleSetVersion !== $result->matchingRuleSetVersion) throw new DomainException('Candidate matching results must use the same matching rule-set version.');
            $candidateEvaluationInstant = (new \DateTimeImmutable($result->evaluationInstant))->setTimezone(new \DateTimeZone('UTC'))->format('U.u');
            $candidateCreatedAt = (new \DateTimeImmutable($result->createdAt))->setTimezone(new \DateTimeZone('UTC'))->format('U.u');
            if ($matchingEvaluationInstant === null) $matchingEvaluationInstant = $candidateEvaluationInstant;
            elseif ($matchingEvaluationInstant !== $candidateEvaluationInstant) throw new DomainException('Candidate matching results must use the same evaluation instant.');
            if ($matchingCreatedAt === null) $matchingCreatedAt = $candidateCreatedAt;
            elseif ($matchingCreatedAt !== $candidateCreatedAt) throw new DomainException('Candidate matching results must belong to the same matching-run creation batch.');
            if (($result->inputRefs['requirementProfile']['id'] ?? null) !== $profile->requirementProfileId
                || ($result->inputRefs['requirementProfile']['version'] ?? null) !== $profile->requirementProfileVersion) {
                throw new DomainException('Candidate matching result does not use the ranking profile requirement snapshot.');
            }
            $candidateRequirementHash = $result->inputRefs['requirementProfileHash'] ?? null;
            if (!is_string($candidateRequirementHash) || preg_match('/^[a-f0-9]{64}$/', $candidateRequirementHash) !== 1) throw new DomainException('Candidate matching result does not expose a valid requirement snapshot hash.');
            if ($requirementProfileHash === null) $requirementProfileHash = $candidateRequirementHash;
            elseif (!hash_equals($requirementProfileHash, $candidateRequirementHash)) throw new DomainException('Candidate matching results must use identical requirement profile content, not only matching IDs and versions.');
        }

        $rules = $profile->rules;
        usort($rules, static fn(PropertyScoreRule $a, PropertyScoreRule $b): int => strcmp($a->propertyId, $b->propertyId));
        $configuredWeight = array_sum(array_map(static fn(PropertyScoreRule $r): int => $r->weight, $rules));
        $rankable = [];
        $unrankable = [];
        $hashCandidates = [];
        foreach ($candidateResults as $participantKey => $result) {
            $participantId = is_int($participantKey) ? (string) $participantKey : $participantKey;
            if (!is_string($participantId) || trim($participantId) === '' || ($result->inputRefs['participantId'] ?? null) !== $participantId) throw new DomainException('Candidate result key does not match the participant pinned in its matching snapshot.');
            $normalizedProperties = $result->properties;
            usort($normalizedProperties, static fn(PropertyMatchResult $a, PropertyMatchResult $b): int => strcmp($a->propertyId, $b->propertyId));
            $propertyResults = [];
            foreach ($normalizedProperties as $property) {
                if (isset($propertyResults[$property->propertyId])) throw new DomainException('Matching result contains duplicate property outcomes.');
                $propertyResults[$property->propertyId] = $property;
            }
            foreach ($rules as $rule) {
                $property = $propertyResults[$rule->propertyId] ?? null;
                if (!$property instanceof PropertyMatchResult) throw new DomainException('Ranking profile references a property absent from a candidate matching result.');
                if ($property->requirementLevel !== RequirementLevel::PREFERRED) throw new DomainException('P2 default ranking may score only PREFERRED properties.');
            }
            $hashCandidates['participant:' . $participantId] = [
                'inputSnapshotHash' => $result->inputSnapshotHash,
                'matchingRuleSetVersion' => $result->matchingRuleSetVersion,
                'eligibility' => $result->eligibility->value,
                'agreementReadiness' => $result->agreementReadiness->value,
                'properties' => array_map(static fn(PropertyMatchResult $property): array => [
                    'propertyId' => $property->propertyId,
                    'requirementLevel' => $property->requirementLevel->value,
                    'outcome' => $property->outcome->value,
                    'evidenceState' => $property->evidenceState->value,
                    'claimComparison' => $property->claimComparison?->value,
                    'eligibilityImpact' => $property->eligibilityImpact,
                    'readinessImpact' => $property->readinessImpact,
                ], $normalizedProperties),
            ];
            if ($result->eligibility !== Eligibility::ELIGIBLE) {
                $status = $result->eligibility === Eligibility::INELIGIBLE ? RankingStatus::NOT_ELIGIBLE : RankingStatus::PENDING;
                $unrankable[] = new RankedCandidate($participantId, $result->runId, $result->inputSnapshotHash, $result->matchingRuleSetVersion, $status, $result->eligibility, null, null, 0, 0, $configuredWeight, []);
                continue;
            }
            $numerator = 0;
            $appliedWeight = 0;
            $contributions = [];
            foreach ($rules as $rule) {
                $property = $propertyResults[$rule->propertyId] ?? null;
                if (!$property instanceof PropertyMatchResult) throw new DomainException('Ranking profile references a property absent from a candidate matching result.');
                if ($property->requirementLevel !== RequirementLevel::PREFERRED) throw new DomainException('P2 default ranking may score only PREFERRED properties.');
                if ($property->outcome === PropertyOutcome::MATCH) {
                    $score = $rule->matchScoreBasisPoints;
                    $included = true;
                    $treatment = 'MATCH_SCORE';
                } elseif ($property->outcome === PropertyOutcome::MISMATCH) {
                    $score = $rule->mismatchScoreBasisPoints;
                    $included = true;
                    $treatment = 'MISMATCH_SCORE';
                } elseif ($rule->missingTreatment === MissingScoreTreatment::SCORE) {
                    $score = $rule->missingScoreBasisPoints;
                    $included = true;
                    $treatment = 'EXPLICIT_MISSING_SCORE';
                } else {
                    $score = null;
                    $included = false;
                    $treatment = 'EXCLUDED_FROM_DENOMINATOR';
                }
                if ($included) {
                    $numerator += $score * $rule->weight;
                    $appliedWeight += $rule->weight;
                }
                $contributions[] = new PropertyScoreContribution($rule->propertyId, $property->propertyCode, $property->outcome, $rule->weight, $score, $included, $treatment);
            }
            if ($appliedWeight === 0) {
                $unrankable[] = new RankedCandidate($participantId, $result->runId, $result->inputSnapshotHash, $result->matchingRuleSetVersion, RankingStatus::NO_SCOREABLE_PROPERTIES, $result->eligibility, null, null, 0, 0, $configuredWeight, $contributions);
                continue;
            }
            $scoreBasisPoints = intdiv(($numerator * 2) + $appliedWeight, 2 * $appliedWeight);
            $coverageBasisPoints = intdiv(($appliedWeight * 20_000) + $configuredWeight, 2 * $configuredWeight);
            if ($coverageBasisPoints < $profile->minimumCoverageBasisPoints) {
                $unrankable[] = new RankedCandidate($participantId, $result->runId, $result->inputSnapshotHash, $result->matchingRuleSetVersion, RankingStatus::BELOW_MINIMUM_COVERAGE, $result->eligibility, null, $scoreBasisPoints, $coverageBasisPoints, $appliedWeight, $configuredWeight, $contributions);
                continue;
            }
            $rankable[] = new RankedCandidate($participantId, $result->runId, $result->inputSnapshotHash, $result->matchingRuleSetVersion, RankingStatus::RANKED, $result->eligibility, null, $scoreBasisPoints, $coverageBasisPoints, $appliedWeight, $configuredWeight, $contributions);
        }

        usort($rankable, static fn(RankedCandidate $a, RankedCandidate $b): int => ($b->scoreBasisPoints <=> $a->scoreBasisPoints) ?: strcmp($a->participantId, $b->participantId));
        $ranked = [];
        $previousScore = null;
        $currentRank = 0;
        foreach ($rankable as $index => $candidate) {
            if ($previousScore === null || $candidate->scoreBasisPoints !== $previousScore) $currentRank = $index + 1;
            $ranked[] = new RankedCandidate($candidate->participantId, $candidate->matchingRunId, $candidate->matchingInputSnapshotHash, $candidate->matchingRuleSetVersion, $candidate->status, $candidate->eligibility, $currentRank, $candidate->scoreBasisPoints, $candidate->coverageBasisPoints, $candidate->appliedWeight, $candidate->configuredWeight, $candidate->contributions);
            $previousScore = $candidate->scoreBasisPoints;
        }
        usort($unrankable, static fn(RankedCandidate $a, RankedCandidate $b): int => strcmp($a->participantId, $b->participantId));
        $ordered = [...$ranked, ...$unrankable];
        ksort($hashCandidates);
        $canonicalRules = array_map(static fn(PropertyScoreRule $rule): array => [
            'matchScoreBasisPoints' => $rule->matchScoreBasisPoints,
            'missingScoreBasisPoints' => $rule->missingScoreBasisPoints,
            'missingTreatment' => $rule->missingTreatment->value,
            'mismatchScoreBasisPoints' => $rule->mismatchScoreBasisPoints,
            'propertyId' => $rule->propertyId,
            'weight' => $rule->weight,
        ], $rules);
        $canonicalCandidates = [];
        foreach ($hashCandidates as $participantKey => $candidate) {
            $canonicalProperties = [];
            foreach ($candidate['properties'] as $property) {
                $canonicalProperties[] = [
                    'claimComparison' => $property['claimComparison'],
                    'eligibilityImpact' => $property['eligibilityImpact'],
                    'evidenceState' => $property['evidenceState'],
                    'outcome' => $property['outcome'],
                    'propertyId' => $property['propertyId'],
                    'readinessImpact' => $property['readinessImpact'],
                    'requirementLevel' => $property['requirementLevel'],
                ];
            }
            $canonicalCandidates[$participantKey] = [
                'agreementReadiness' => $candidate['agreementReadiness'],
                'eligibility' => $candidate['eligibility'],
                'inputSnapshotHash' => $candidate['inputSnapshotHash'],
                'matchingRuleSetVersion' => $candidate['matchingRuleSetVersion'],
                'properties' => $canonicalProperties,
            ];
        }
        $canonicalHashPayload = [
            'candidateMatchingResults' => $canonicalCandidates,
            'rankingProfile' => [
                'id' => $profile->profileId,
                'minimumCoverageBasisPoints' => $profile->minimumCoverageBasisPoints,
                'requirementProfileId' => $profile->requirementProfileId,
                'requirementProfileVersion' => $profile->requirementProfileVersion,
                'rules' => $canonicalRules,
                'version' => $profile->version,
            ],
        ];
        // All associative keys are explicitly emitted in lexical order and all
        // collections are sorted above. Direct encoding avoids recursive
        // CanonicalJson normalization crashing PHP 8.2 on 100x100 HTTP ranking.
        $canonicalJson = json_encode(
            $canonicalHashPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $inputHash = hash('sha256', $canonicalJson);
        $result = new RankingRunResult($runId, $createdAt, $matchingEvaluationInstant === null ? '' : (new \DateTimeImmutable($candidateResults[array_key_first($candidateResults)]->evaluationInstant))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'), $profile->profileId, $profile->version, $profile->requirementProfileId, $profile->requirementProfileVersion, $inputHash, $ordered);
        return $result;
    }
}

final class MatchingEngine
{
    public function __construct(private readonly ProfileResolver $resolver = new ProfileResolver()) {}

    public function match(MatchingInput $input): MatchingResult
    {
        $diagnostic = static function (string $stage): void {
        };
        $this->validateEvidenceSnapshot($input);
        $results = [];
        $auditTrace = [];
        $eligibility = Eligibility::ELIGIBLE;
        $readiness = AgreementReadiness::READY;
        $requirements = $input->requirements->properties;
        usort($requirements, static fn(RequirementProperty $a, RequirementProperty $b): int => $a->definition->code <=> $b->definition->code);

        foreach ($requirements as $requirement) {
            $definition = $requirement->definition;
            $resolution = $this->resolver->resolve($definition->propertyId, $input);
            foreach ($resolution->auditTrace as $entry) $auditTrace[] = $entry + ['propertyId' => $definition->propertyId];
            if ($resolution->outcome === PropertyOutcome::CONFLICT) $result = $this->nonValueResult($requirement, PropertyOutcome::CONFLICT, 'PROFILE_VALUE_CONFLICT', 'Competing values exist at the same profile precedence.');
            elseif ($resolution->assignment === null) $result = $this->nonValueResult($requirement, PropertyOutcome::UNKNOWN, 'VALUE_UNKNOWN', 'No applicable disclosed value is available.');
            else {
                $assignment = $resolution->assignment;
                if ($assignment->definitionVersion !== $definition->version) {
                    $result = $this->definitionVersionMismatchResult($requirement);
                } else {
                    $this->validateValue($definition, $assignment->value);
                    $result = $this->evaluateAssignment($requirement, $assignment, $input);
                }
            }
            $results[] = $result;
            [$eligibility, $readiness] = $this->aggregate($eligibility, $readiness, $requirement, $result);
        }

        $sortedRequirements = $input->requirements->properties;
        usort($sortedRequirements, static fn(RequirementProperty $a, RequirementProperty $b): int => strcmp($a->definition->propertyId, $b->definition->propertyId));
        $sortedEvidence = $input->evidenceRecords;
        usort($sortedEvidence, static fn(EvidenceRecord $a, EvidenceRecord $b): int => strcmp($a->evidenceId, $b->evidenceId) ?: ($a->revision <=> $b->revision));
        $sortedGrants = $input->disclosureSnapshot->grants;
        usort($sortedGrants, static fn(DisclosureGrant $a, DisclosureGrant $b): int => strcmp($a->grantId, $b->grantId) ?: ($a->revision <=> $b->revision));
        $hashPayload = [
            'requirements' => ['profileId' => $input->requirements->profileId, 'version' => $input->requirements->version, 'projectId' => $input->requirements->projectId, 'roleTemplateId' => $input->requirements->roleTemplateId, 'roleTemplateVersion' => $input->requirements->roleTemplateVersion, 'properties' => $sortedRequirements],
            'roleAssignment' => $input->roleAssignment,
            'projection' => $input->projection,
            'disclosureSnapshot' => ['snapshotId' => $input->disclosureSnapshot->snapshotId, 'grants' => $sortedGrants],
            'evidenceRecords' => $sortedEvidence,
            'evaluationInstant' => $input->evaluationInstant,
            'matchingRuleSetVersion' => $input->matchingRuleSetVersion,
        ];
        $inputHash = CanonicalJson::hash($hashPayload);
        $requirementProfilePayload = [
            'profileId' => $input->requirements->profileId,
            'version' => $input->requirements->version,
            'projectId' => $input->requirements->projectId,
            'roleTemplateId' => $input->requirements->roleTemplateId,
            'roleTemplateVersion' => $input->requirements->roleTemplateVersion,
            'properties' => array_map(static fn(RequirementProperty $property): array => [
                'definition' => [
                    'propertyId' => $property->definition->propertyId,
                    'version' => $property->definition->version,
                    'code' => $property->definition->code,
                    'valueType' => $property->definition->valueType,
                    'cardinality' => $property->definition->cardinality,
                    'allowedValues' => $property->definition->allowedValues,
                ],
                'level' => $property->level->value,
                'comparator' => $property->comparator->value,
                'constraint' => $property->constraint,
                'evidenceRequired' => $property->evidenceRequired,
                'negotiable' => $property->negotiable,
                'missingEligibility' => $property->missingEligibility->value,
                'unverifiedEligibility' => $property->unverifiedEligibility->value,
                'rejectedEligibility' => $property->rejectedEligibility->value,
            ], $sortedRequirements),
        ];
        // The payload is an explicit scalar/array DTO, so canonicalize its
        // associative keys and SET values without reflecting over domain
        // objects. Direct json_encode here produced insertion-order hashes
        // that disagreed with CanonicalJson::hash() at negotiation start.
        $requirementProfileHash = CanonicalJson::hashArray($requirementProfilePayload);
        $result = new MatchingResult($input->runId, $input->createdAt, $input->evaluationInstant, $inputHash, $input->matchingRuleSetVersion, $eligibility, $readiness, $results, $auditTrace, [
            'requirementProfile' => ['id' => $input->requirements->profileId, 'version' => $input->requirements->version],
            'requirementProfileHash' => $requirementProfileHash,
            'participantId' => $input->roleAssignment->participantId,
            'roleAssignmentId' => $input->roleAssignment->roleAssignmentId,
            'profileSnapshots' => $input->projection->profileRefs,
            'disclosureSnapshotId' => $input->disclosureSnapshot->snapshotId,
            'disclosureGrantRevisions' => $input->projection->grantRefs,
        ]);
        return $result;
    }

    private function evaluateAssignment(RequirementProperty $requirement, PropertyAssignment $assignment, MatchingInput $input): PropertyMatchResult
    {
        $evidence = $this->evidenceFor($assignment, $input->evidenceRecords);
        $evidenceState = $requirement->evidenceRequired ? ($evidence?->state ?? EvidenceState::NOT_SUBMITTED) : EvidenceState::NOT_REQUIRED;
        if (!$requirement->evidenceRequired && $evidence !== null) throw new DomainException('Evidence record supplied for a property whose policy is NOT_REQUIRED.');
        if ($requirement->evidenceRequired && $evidenceState === EvidenceState::NOT_REQUIRED) throw new DomainException('Evidence snapshot cannot mark a required-evidence property as NOT_REQUIRED.');
        $normalizedValue = $assignment->value;
        if ($requirement->definition->valueType === 'SET') { $normalizedValue = array_values(array_unique($normalizedValue)); sort($normalizedValue, SORT_STRING); }
        $claimComparison = $this->compare($requirement, $normalizedValue) ? PropertyOutcome::MATCH : PropertyOutcome::MISMATCH;
        $provenance = [
            'assignmentId' => $assignment->assignmentId, 'assignmentRevision' => $assignment->revision,
            'context' => $assignment->contextType->value, 'contextId' => $assignment->contextId,
            'sourceType' => $assignment->sourceType, 'sourceReference' => $assignment->sourceReference,
            'declaredBy' => $assignment->declaredBy, 'declaredAt' => $assignment->declaredAt,
        ];
        $evidenceDecision = $evidence === null ? null : [
            'evidenceId' => $evidence->evidenceId, 'revision' => $evidence->revision,
            'assignmentId' => $evidence->assignmentId, 'assignmentRevision' => $evidence->assignmentRevision, 'state' => $evidence->state->value,
            'immutableReference' => $evidence->immutableReference, 'contentHash' => $evidence->contentHash,
            'submittedBy' => $evidence->submittedBy, 'submittedAt' => $evidence->submittedAt,
            'reviewedBy' => $evidence->reviewedBy, 'decisionAt' => $evidence->decisionAt,
            'reason' => $evidence->reason, 'verificationRuleVersion' => $evidence->verificationRuleVersion,
        ];
        if ($requirement->evidenceRequired && $evidenceState !== EvidenceState::VERIFIED && $evidenceState !== EvidenceState::REJECTED) {
            return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, PropertyOutcome::UNVERIFIED, $normalizedValue, 'DECLARED', $evidenceState, $claimComparison, $requirement->level === RequirementLevel::MANDATORY ? $requirement->unverifiedEligibility->value : null, $requirement->level === RequirementLevel::CONTRACTUAL ? 'PENDING' : null, ['EVIDENCE_NOT_VERIFIED'], 'The declared value is provisional because required evidence has not been verified.', $provenance, $evidenceDecision);
        }
        if ($requirement->evidenceRequired && $evidenceState === EvidenceState::REJECTED) {
            return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, PropertyOutcome::EVIDENCE_REJECTED, $normalizedValue, 'DECLARED', $evidenceState, null, $requirement->level === RequirementLevel::MANDATORY ? $requirement->rejectedEligibility->value : null, $requirement->level === RequirementLevel::CONTRACTUAL ? 'PENDING' : null, ['EVIDENCE_REJECTED'], 'Required evidence was rejected; the claim is not treated as verified or automatically false.', $provenance, $evidenceDecision);
        }
        if ($claimComparison === PropertyOutcome::MATCH) {
            return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, PropertyOutcome::MATCH, $normalizedValue, 'DECLARED', $evidenceState, null, null, null, ['REQUIREMENT_SATISFIED'], 'The disclosed value satisfies the effective requirement.', $provenance, $evidenceDecision);
        }
        if ($requirement->level === RequirementLevel::CONTRACTUAL && $requirement->negotiable) {
            return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, PropertyOutcome::NEGOTIABLE, $normalizedValue, 'DECLARED', $evidenceState, null, null, 'READY', ['CONTRACTUAL_VALUE_NEGOTIABLE'], 'The value is available and may be presented for negotiation.', $provenance, $evidenceDecision);
        }
        return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, PropertyOutcome::MISMATCH, $normalizedValue, 'DECLARED', $evidenceState, null, $requirement->level === RequirementLevel::MANDATORY ? 'FAIL' : null, $requirement->level === RequirementLevel::CONTRACTUAL ? 'BLOCKED' : null, ['REQUIREMENT_NOT_SATISFIED'], 'The disclosed value does not satisfy the effective requirement.', $provenance, $evidenceDecision);
    }

    private function nonValueResult(RequirementProperty $requirement, PropertyOutcome $outcome, string $reason, string $explanation): PropertyMatchResult
    {
        $eligibilityImpact = null;
        $readinessImpact = null;
        if ($requirement->level === RequirementLevel::MANDATORY) $eligibilityImpact = $outcome === PropertyOutcome::CONFLICT ? GateConsequence::PENDING->value : $requirement->missingEligibility->value;
        if ($requirement->level === RequirementLevel::CONTRACTUAL) $readinessImpact = AgreementReadiness::BLOCKED->value;
        return new PropertyMatchResult($requirement->definition->propertyId, $requirement->definition->code, $requirement->definition->version, $requirement->level, $outcome, null, 'NOT_PROVIDED', $requirement->evidenceRequired ? EvidenceState::NOT_SUBMITTED : EvidenceState::NOT_REQUIRED, null, $eligibilityImpact, $readinessImpact, [$reason], $explanation, [], null);
    }

    private function definitionVersionMismatchResult(RequirementProperty $requirement): PropertyMatchResult
    {
        $eligibilityImpact = $requirement->level === RequirementLevel::MANDATORY ? GateConsequence::PENDING->value : null;
        $readinessImpact = $requirement->level === RequirementLevel::CONTRACTUAL ? AgreementReadiness::PENDING->value : null;
        return new PropertyMatchResult(
            $requirement->definition->propertyId,
            $requirement->definition->code,
            $requirement->definition->version,
            $requirement->level,
            PropertyOutcome::UNKNOWN,
            null,
            'NOT_PROVIDED',
            $requirement->evidenceRequired ? EvidenceState::NOT_SUBMITTED : EvidenceState::NOT_REQUIRED,
            null,
            $eligibilityImpact,
            $readinessImpact,
            ['PROPERTY_DEFINITION_VERSION_MISMATCH'],
            'The disclosed value references an incompatible property definition version and was excluded from comparison. A catalog version mismatch is an unresolved assessment, not proof that the participant failed the requirement.',
            [],
            null,
        );
    }

    private function aggregate(Eligibility $eligibility, AgreementReadiness $readiness, RequirementProperty $requirement, PropertyMatchResult $result): array
    {
        if ($requirement->level === RequirementLevel::MANDATORY) {
            $impact = $result->eligibilityImpact;
            if ($impact === 'FAIL') $eligibility = Eligibility::INELIGIBLE;
            elseif ($impact === 'PENDING' && $eligibility !== Eligibility::INELIGIBLE) $eligibility = Eligibility::PENDING;
        }
        if ($requirement->level === RequirementLevel::CONTRACTUAL) {
            $impact = $result->readinessImpact;
            if ($impact === 'BLOCKED') $readiness = AgreementReadiness::BLOCKED;
            elseif ($impact === 'PENDING' && $readiness !== AgreementReadiness::BLOCKED) $readiness = AgreementReadiness::PENDING;
        }
        return [$eligibility, $readiness];
    }

    private function compare(RequirementProperty $requirement, mixed $value): bool
    {
        $constraint = $requirement->constraint;
        return match ($requirement->comparator) {
            Comparator::MIN => is_numeric($value) && DecimalExact::compare($value, $constraint['min']) >= 0,
            Comparator::MAX => is_numeric($value) && DecimalExact::compare($value, $constraint['max']) <= 0,
            Comparator::RANGE => is_numeric($value) && DecimalExact::compare($value, $constraint['min']) >= 0 && DecimalExact::compare($value, $constraint['max']) <= 0,
            Comparator::EXACT => match ($requirement->definition->valueType) {
                'INTEGER' => is_int($value) && is_int($constraint['value']) && $value === $constraint['value'],
                'DECIMAL' => DecimalExact::equals($value, $constraint['value']),
                'SET' => is_array($value) && is_array($constraint['value'])
                    && self::sameStringSet($value, $constraint['value']),
                default => $value === $constraint['value'],
            },
            Comparator::ANY_OF => array_intersect($value, $constraint['values']) !== [],
            Comparator::ALL_OF => array_diff($constraint['values'], $value) === [],
        };
    }

    private static function decimalEquals(int|float $left, int|float $right): bool
    {
        // A PHP float cannot preserve every integer or cent above 2^53-1.
        // Fail closed instead of treating a rounded input as an exact DECIMAL.
        $maxExactFloatInteger = 9007199254740991;
        if ((is_float($left) && abs($left) > $maxExactFloatInteger)
            || (is_float($right) && abs($right) > $maxExactFloatInteger)) return false;
        return self::canonicalDecimal($left) === self::canonicalDecimal($right);
    }

    private static function canonicalDecimal(int|float $value): string
    {
        if (is_int($value)) return (string) $value;
        if (!is_finite($value)) return 'invalid';
        $raw = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $sign = '';
        if (str_starts_with($raw, '-')) { $sign = '-'; $raw = substr($raw, 1); }
        $parts = preg_split('/e/i', $raw);
        $mantissa = $parts[0];
        $exponent = isset($parts[1]) ? (int) $parts[1] : 0;
        $dot = strpos($mantissa, '.');
        $fraction = $dot === false ? 0 : strlen($mantissa) - $dot - 1;
        $digits = str_replace('.', '', $mantissa);
        $scale = $fraction - $exponent;
        if ($scale <= 0) $digits .= str_repeat('0', -$scale);
        elseif (strlen($digits) <= $scale) $digits = str_repeat('0', $scale - strlen($digits) + 1) . $digits;
        if ($scale > 0) $digits = substr($digits, 0, -$scale) . '.' . substr($digits, -$scale);
        if (str_contains($digits, '.')) $digits = rtrim(rtrim($digits, '0'), '.');
        $digits = ltrim($digits, '0');
        if ($digits === '' || str_starts_with($digits, '.')) $digits = '0' . $digits;
        return ($digits === '0' ? '' : $sign) . $digits;
    }

    private static function sameStringSet(array $left, array $right): bool
    {
        if (!array_is_list($left) || !array_is_list($right)) return false;
        foreach ([$left, $right] as $items) {
            if (array_reduce($items, static fn(bool $ok, mixed $item): bool => $ok && is_string($item), true) === false) return false;
        }
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);
        return $left === $right;
    }

    private function validateValue(PropertyDefinition $definition, mixed $value): void
    {
        $valid = match ($definition->valueType) {
            'DECIMAL' => is_int($value) || is_float($value),
            'INTEGER' => is_int($value),
            'STRING' => is_string($value),
            'BOOLEAN' => is_bool($value),
            'ENUM' => is_string($value) && ($definition->allowedValues === [] || in_array($value, $definition->allowedValues, true)),
            'SET' => is_array($value) && array_is_list($value) && count($value) === count(array_unique($value)) && array_reduce($value, fn(bool $carry, mixed $item): bool => $carry && is_string($item) && ($definition->allowedValues === [] || in_array($item, $definition->allowedValues, true)), true),
            default => false,
        };
        if (!$valid) throw new DomainException("Invalid value for property {$definition->code}.");
    }

    /** @param list<EvidenceRecord> $records */
    private function evidenceFor(PropertyAssignment $assignment, array $records): ?EvidenceRecord
    {
        $matches = array_values(array_filter($records, static fn(EvidenceRecord $record): bool => $record->assignmentId === $assignment->assignmentId && $record->assignmentRevision === $assignment->revision && $record->propertyId === $assignment->propertyId));
        if (count($matches) > 1) throw new DomainException('P1 requires one pinned evidence decision record per assignment revision.');
        return $matches[0] ?? null;
    }

    /** @param list<EvidenceRecord> $records */
    private function validateEvidenceSnapshot(MatchingInput $input): void
    {
        $seen = [];
        foreach ($input->evidenceRecords as $record) {
            $key = $record->evidenceId . ':' . $record->revision;
            if (isset($seen[$key])) throw new DomainException('Duplicate evidence record revision in snapshot.');
            $seen[$key] = true;
            if ($record->submittedAt !== null && new \DateTimeImmutable($record->submittedAt) > new \DateTimeImmutable($input->evaluationInstant)) throw new DomainException('Evidence submission occurs after the matching evaluation instant.');
            if (($record->state === EvidenceState::VERIFIED || $record->state === EvidenceState::REJECTED) && new \DateTimeImmutable($record->decisionAt) > new \DateTimeImmutable($input->evaluationInstant)) throw new DomainException('Evidence decision occurs after the matching evaluation instant.');
        }
    }
}
