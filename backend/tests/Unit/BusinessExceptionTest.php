<?php

use App\Shared\Exceptions\BusinessException;

it('keeps the error code, status and details', function () {
    $e = new BusinessException('seat_limit_reached', 'No seats left.', 409, ['limit' => 10]);

    expect($e->errorCode)->toBe('seat_limit_reached')
        ->and($e->status)->toBe(409)
        ->and($e->details)->toBe(['limit' => 10])
        ->and($e->getMessage())->toBe('No seats left.');
});

it('defaults to 422', function () {
    expect((new BusinessException('x', 'y'))->status)->toBe(422);
});

it('rejects statuses other than 403, 409 and 422', function (int $status) {
    new BusinessException('x', 'y', $status);
})->with([200, 400, 404, 500])->throws(InvalidArgumentException::class);
