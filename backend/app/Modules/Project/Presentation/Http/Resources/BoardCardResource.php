<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use Illuminate\Http\Request;

/**
 * A task as a card of the board: the task without its description, which can be long and which no card shows.
 */
class BoardCardResource extends TaskResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $card = parent::toArray($request);
        unset($card['description']);

        return $card;
    }
}
