<?php

declare(strict_types=1);

namespace App\Queries\Account;

use App\Account\AdminAction;
use App\Account\Email;
use App\Account\RiderName;
use App\Queries\RowReader;
use App\Routes\SavedLeg;
use Illuminate\Support\Facades\DB;

/**
 * The rider's export and the Your data page. Password, two-factor secrets,
 * recovery codes, and the remember token are never selected.
 */
final class PersonalDataQuery
{
    public function page(int $riderId): PrivacyPage
    {
        $account = $this->account($riderId);

        return new PrivacyPage(
            new RiderName($account->string('name')),
            new Email($account->string('email')),
            $account->iso('email_verified_at'),
            $account->optionalString('two_factor_confirmed_at') !== null,
            $account->iso('created_at'),
            $this->summaries($riderId),
            array_map(
                fn (array $avoided): array => ['name' => $avoided['name'], 'created_at' => $avoided['created_at']],
                $this->avoidedStretches($riderId),
            ),
        );
    }

    public function document(int $riderId): PersonalDataDocument
    {
        $account = $this->account($riderId);

        return new PersonalDataDocument(
            now()->toIso8601String(),
            new RiderName($account->string('name')),
            new Email($account->string('email')),
            $account->iso('email_verified_at'),
            $account->optionalString('two_factor_confirmed_at') !== null,
            $account->iso('created_at'),
            $account->iso('updated_at'),
            $this->routes($riderId),
            $this->releaseNotesRead($riderId),
            $this->connections($riderId),
            $account->iso('last_seen_at'),
            new RiderRoles()->of($riderId)->value,
            $this->adminActions($riderId),
            $account->optionalString('pending_email'),
            $account->iso('toured_at'),
            $this->avoidedStretches($riderId),
        );
    }

    /**
     * @return list<array{name: string|null, way_id: int|null, sport: string, latitude: float, longitude: float, shape: list<array{0: float, 1: float}>, created_at: string|null}>
     */
    private function avoidedStretches(int $riderId): array
    {
        $rows = DB::table('avoided_stretches')
            ->where('user_id', $riderId)->oldest()
            ->orderBy('id')
            ->get(['name', 'way_id', 'sport', 'latitude', 'longitude', 'shape', 'created_at']);

        $avoided = [];

        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $wayId = $reader->mixed('way_id');
            $avoided[] = [
                'name' => $reader->optionalString('name'),
                'way_id' => is_numeric($wayId) ? (int) $wayId : null,
                'sport' => $reader->string('sport'),
                'latitude' => $reader->float('latitude'),
                'longitude' => $reader->float('longitude'),
                'shape' => $reader->line('shape'),
                'created_at' => $reader->iso('created_at'),
            ];
        }

        return $avoided;
    }

    /**
     * The accounts the rider connected, what Traceway keeps about each, and the routes that went to each, without
     * the keys any of them gave.
     *
     * @return list<array{service: string, account_number: string|null, account: string|null, allowed: list<string>, connected_at: string|null, last_signed_in_at: string|null, last_sent_at: string|null, sent: list<array{saved_route_id: string, leg: int, url: string|null, sent_at: string|null}>}>
     */
    private function connections(int $riderId): array
    {
        $rows = DB::table('connected_accounts')
            ->where('user_id', $riderId)
            ->orderBy('provider')
            ->get(['provider', 'provider_user_id', 'account_label', 'scopes', 'connected_at', 'last_signed_in_at', 'last_sent_at']);

        $sent = [];

        foreach (DB::table('sent_routes')->where('user_id', $riderId)->oldest('sent_at')->get(['service', 'saved_route_id', 'leg', 'external_url', 'sent_at']) as $row) {
            $reader = new RowReader($row);
            $sent[$reader->string('service')][] = [
                'saved_route_id' => $reader->string('saved_route_id'),
                'leg' => $reader->int('leg'),
                'url' => $reader->optionalString('external_url'),
                'sent_at' => $reader->iso('sent_at'),
            ];
        }

        $connections = [];

        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $service = $reader->string('provider');
            $scopes = $reader->optionalString('scopes');
            $allowed = $scopes === null ? [] : json_decode($scopes, associative: true);

            $connections[] = [
                'service' => $service,
                'account_number' => $reader->optionalString('provider_user_id'),
                'account' => $reader->optionalString('account_label'),
                'allowed' => is_array($allowed) ? array_values(array_filter($allowed, is_string(...))) : [],
                'connected_at' => $reader->iso('connected_at'),
                'last_signed_in_at' => $reader->iso('last_signed_in_at'),
                'last_sent_at' => $reader->iso('last_sent_at'),
                'sent' => $sent[$service] ?? [],
            ];
        }

        return $connections;
    }

    /**
     * @return list<array{tag: string, read_at: string|null}>
     */
    private function releaseNotesRead(int $riderId): array
    {
        $rows = DB::table('release_reads')
            ->join('releases', 'releases.id', '=', 'release_reads.release_id')
            ->where('release_reads.user_id', $riderId)
            ->oldest('release_reads.read_at')
            ->get(['releases.tag', 'release_reads.read_at']);

        $read = [];

        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $read[] = [
                'tag' => $reader->string('tag'),
                'read_at' => $reader->iso('read_at'),
            ];
        }

        return $read;
    }

    /**
     * What the people who run Traceway did to this account. Who did it is not part of the rider's data.
     *
     * @return list<array{action: string, at: string|null}>
     */
    private function adminActions(int $riderId): array
    {
        $actions = [];

        foreach (DB::table('admin_actions')->where('rider_id', $riderId)->oldest('created_at')->get(['action', 'created_at']) as $row) {
            $reader = new RowReader($row);
            $adminAction = AdminAction::tryFrom($reader->string('action'));
            $actions[] = [
                'action' => $adminAction instanceof AdminAction ? $adminAction->label() : $reader->string('action'),
                'at' => $reader->iso('created_at'),
            ];
        }

        return $actions;
    }

    private function account(int $riderId): RowReader
    {
        $row = DB::table('users')->where('id', $riderId)->first([
            'name',
            'email',
            'email_verified_at',
            'two_factor_confirmed_at',
            'created_at',
            'updated_at',
            'last_seen_at',
            'pending_email',
            'toured_at',
        ]);

        abort_if($row === null, 404);

        return new RowReader($row);
    }

    /**
     * @return list<SavedRouteSummary>
     */
    private function summaries(int $riderId): array
    {
        $rows = DB::table('saved_routes')
            ->where('user_id', $riderId)->latest()
            ->orderByDesc('id')
            ->get(['name', 'sport', 'distance_metres', 'created_at']);

        $routes = [];

        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $routes[] = new SavedRouteSummary(
                $reader->string('name'),
                $reader->string('sport'),
                $reader->int('distance_metres'),
                $reader->iso('created_at'),
            );
        }

        return $routes;
    }

    /**
     * @return list<ExportedRoute>
     */
    private function routes(int $riderId): array
    {
        $rows = DB::table('saved_routes')
            ->where('user_id', $riderId)->oldest()
            ->orderBy('id')
            ->get([
                'name',
                'sport',
                'surface',
                'elevation',
                'roads',
                'distance_metres',
                'ascent_metres',
                'coordinates',
                'user_coordinates',
                'finish_coordinates',
                'layout',
                'legs',
                'details',
                'created_at',
                'updated_at',
            ]);

        $routes = [];

        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $routes[] = new ExportedRoute(
                $reader->string('name'),
                $reader->string('sport'),
                $reader->string('surface'),
                $reader->string('elevation'),
                $reader->string('roads'),
                $reader->int('distance_metres'),
                $reader->int('ascent_metres'),
                $reader->line('coordinates'),
                $reader->optionalLine('user_coordinates'),
                $reader->optionalLine('finish_coordinates'),
                $reader->iso('created_at'),
                $reader->iso('updated_at'),
                $reader->optionalString('layout'),
                array_map(fn (SavedLeg $savedLeg): array => $savedLeg->toStored(), $reader->legs('legs')),
                $reader->details('details')?->toArray(),
            );
        }

        return $routes;
    }
}
