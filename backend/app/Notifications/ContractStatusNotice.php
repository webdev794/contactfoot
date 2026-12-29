<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Data › "Free agents" bells for the clubs' own contract-status decisions (decisions.md 2026-12-29), database only, in
 * the bell's format {"key", "params"} (the bell isolates every name for right-to-left languages):
 * - waiting — to every staff member of the player's current club: a player named the club on their latest season and
 *   declared a contract status for it to confirm (params player, club; `contract_player_id`: the bell opens Contract
 *   confirmations on Free agents, and the bell goes when that player's account is erased). One per declaration and
 *   club (ContractBells). None when the club is not on Contactfoot: the team confirms those (Administration part 3b).
 * - club_confirmed, club_rejected — to the player when their club decides (param club; `contract_club_id`: the bell
 *   opens Free agents). Never who decided; clubs give no reason.
 */
class ContractStatusNotice extends Notification
{
    public const KINDS = ['waiting', 'club_confirmed', 'club_rejected'];

    /**
     * @param  array<string, string>  $params
     * @param  array<string, int>  $extra  contract_player_id (waiting) or contract_club_id (decisions)
     */
    public function __construct(public string $kind, public array $params, public array $extra) {}

    public static function typeFor(string $kind): string
    {
        return 'notifications.contract_'.$kind;
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_map(self::typeFor(...), self::KINDS);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::typeFor($this->kind);
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return ['key' => self::typeFor($this->kind), 'params' => $this->params, ...$this->extra];
    }
}
