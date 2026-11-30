<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Live;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\LineStatus;

/**
 * Reads only: nothing here orders, refills or blocks a line.
 */
final class LinesLiveTest extends LiveTestCase
{
    public function testTheListOfLinesAndItsFilters(): void
    {
        $lines = self::esimba()->lines();

        $page = $lines->list(1, 5)['sim_cards'];
        self::assertIsArray($page);
        self::assertIsArray($page['items'] ?? null);
        self::assertSame(1, $page['current_page'] ?? null);
        self::assertIsInt($page['last_page'] ?? null);

        $activated = $lines->list(1, 5, LineStatus::Activated, false, true)['sim_cards'];
        self::assertIsArray($activated);
        self::assertIsArray($activated['items'] ?? null);

        $filters = $lines->filterData()['filters'];
        self::assertIsArray($filters);
        self::assertIsArray($filters['status_id'] ?? null);
        self::assertSame(
            array_map(static fn (LineStatus $status): int => $status->value, LineStatus::cases()),
            array_map(intval(...), array_keys($filters['status_id'])),
            'The statuses of the SDK and of the server differ',
        );

        $seen = 0;
        foreach ($lines->iterate(5) as $line) {
            self::assertNotSame([], $line);
            if (++$seen >= 12) {
                break;
            }
        }
        self::note(sprintf('lines: total %s, pages %d, read in the loop: %d; statuses: %s', is_scalar($page['total'] ?? null) ? (string) $page['total'] : '?', $page['last_page'], $seen, implode(', ', array_filter($filters['status_id'], is_string(...)))));
    }

    public function testALineThatIsNotThere(): void
    {
        $lines = self::esimba()->lines();

        foreach ([
            'details'           => static fn (): mixed => $lines->get('8900000000000000000'),
            'available refills' => static fn (): mixed => $lines->availableRefills('8900000000000000000'),
            'audit logs'        => static fn (): mixed => $lines->auditLogs('8900000000000000000'),
        ] as $what => $call) {
            try {
                $call();
                self::fail('Expected a NotFoundException for ' . $what);
            } catch (NotFoundException $e) {
                self::note($what . ' of a missing line: HTTP ' . $e->httpStatus() . ', code ' . ($e->errorCode() ?? 'none'));
                if ($e->errorCode() !== null) {
                    self::assertSame(ErrorCode::LINE_NOT_FOUND, $e->errorCode());
                }
            }
        }

        $transactions = $lines->transactions('8900000000000000000')['transactions'];
        self::assertIsArray($transactions);
        self::assertSame([], $transactions['data'] ?? null);
    }
}
