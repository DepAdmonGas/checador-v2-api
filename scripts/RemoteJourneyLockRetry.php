<?php
declare(strict_types=1);

/** Bounded retry for the journey advisory lock, before the workflow can write. */
final class RemoteJourneyLockRetry
{
    public const MAX_ATTEMPTS = 3;

    /** @return array{ok:bool,attempts:int,result?:array,reason?:string} */
    public static function run(callable $operation, ?callable $pause = null): array
    {
        $pause ??= static function (int $milliseconds): void { usleep($milliseconds * 1000); };
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                return ['ok'=>true, 'attempts'=>$attempt, 'result'=>$operation()];
            } catch (RuntimeException $exception) {
                if ($exception->getMessage() !== 'JOURNEY_LOCK_UNAVAILABLE') throw $exception;
                if ($attempt === self::MAX_ATTEMPTS) {
                    return ['ok'=>false, 'attempts'=>$attempt, 'reason'=>'JOURNEY_LOCK_UNAVAILABLE'];
                }
                $pause($attempt * 100);
            }
        }
        return ['ok'=>false, 'attempts'=>self::MAX_ATTEMPTS, 'reason'=>'JOURNEY_LOCK_UNAVAILABLE'];
    }
}
