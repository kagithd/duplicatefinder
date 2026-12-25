<?php
declare(strict_types=1);

require __DIR__ . '/../../lib/Exception/EvidenceConflictException.php';
require __DIR__ . '/../../lib/Db/PlanMapper.php';
require __DIR__ . '/../../lib/Db/ReviewMapper.php';
require __DIR__ . '/../../lib/Service/ReviewService.php';
require __DIR__ . '/../../lib/Service/PlanService.php';

use OCA\DuplicateFinder\Db\PlanMapper;
use OCA\DuplicateFinder\Db\ReviewMapper;
use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCA\DuplicateFinder\Service\PlanService;
use OCA\DuplicateFinder\Service\ReviewService;

class RoutePlanMapper extends PlanMapper {
    public array $record;
    public function __construct() {}
    public function revision(string $planId, int $revision): ?array { return $this->record; }
    public function headRevision(string $planId): ?int { return 3; }
}
class RouteIndexMapper extends ReviewMapper {
    public string $hash;
    public function __construct() {}
    public function candidateHash(int $appRef): ?string { return $this->hash; }
}
class RouteReviewService extends ReviewService {
    public array $refs;
    public array $page;
    public array $calls = [];
    public function __construct() {}
    public function reference(int $appRef): ?array { return $this->refs[$appRef] ?? null; }
    public function members(string $hash, int $cursor, int $limit): array {
        $this->calls[] = [$hash, $cursor, $limit];
        return $this->page;
    }
}
function check(bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
}

$hash = str_repeat('a', 64);
$source = ['availability'=>'available', 'storageId'=>'home::a', 'nodeId'=>10, 'path'=>'/a/files/copy'];
$kept = ['availability'=>'available', 'storageId'=>'home::b', 'nodeId'=>20, 'path'=>'/b/files/original'];
$plans = new RoutePlanMapper();
$plans->record = ['hash'=>$hash, 'members'=>[
    ['appRef'=>1, 'action'=>'remove', 'keepRef'=>2, 'observed'=>$source],
    ['appRef'=>2, 'action'=>'keep', 'keepRef'=>null, 'observed'=>$kept],
]];
$index = new RouteIndexMapper(); $index->hash = $hash;
$review = new RouteReviewService(); $review->refs = [1=>$source, 2=>$kept];
$review->page = ['items'=>[
    ['id'=>11, 'storageId'=>'shared::/team-a', 'nodeId'=>10, 'availability'=>'available', 'accessUser'=>'c', 'path'=>'/c/files/shared'],
    ['id'=>12, 'storageId'=>'shared::/team-b', 'nodeId'=>20, 'availability'=>'available', 'accessUser'=>'b', 'path'=>'/b/files/original'],
    ['id'=>13, 'storageId'=>'home::d', 'nodeId'=>30, 'availability'=>'available', 'accessUser'=>'d', 'path'=>'/d/files/third'],
    ['id'=>14, 'storageId'=>null, 'nodeId'=>null, 'availability'=>'unavailable', 'indexPath'=>'/e/files/gone'],
], 'nextCursor'=>14];
$service = (new ReflectionClass(PlanService::class))->newInstanceWithoutConstructor();
foreach (['mapper'=>$plans, 'index'=>$index, 'review'=>$review] as $name=>$value) {
    $property = new ReflectionProperty(PlanService::class, $name);
    $property->setValue($service, $value);
}
$result = $service->indexedRoutes(str_repeat('b', 32), 3, 1, 5);
check(array_column($result['items'], 'relation') === ['proposed_removal', 'selected_kept_file', 'other_file', 'unresolved'], 'Incorrect physical-file relation');
check($result['nextCursor'] === 14 && $result['executable'] === false, 'Page metadata missing');
check($review->calls === [[$hash, 5, 50]], 'Index query is not bounded');
$index->hash = str_repeat('c', 64);
try { $service->indexedRoutes(str_repeat('b', 32), 3, 1, 0); throw new RuntimeException('Stale anchor accepted'); }
catch (EvidenceConflictException $e) { check($review->calls === [[$hash, 5, 50]], 'Index queried after stale anchor'); }
echo "Indexed route regression OK\n";
