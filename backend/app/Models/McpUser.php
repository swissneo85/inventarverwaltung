<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Passport\PersonalAccessTokenResult;
use LogicException;

/**
 * Benutzer, wie ihn der OAuth-Guard «api» (Passport) für /mcp liefert.
 *
 * Gleiche Tabelle und gleiche Rechte wie User. Eigene Klasse nur, weil die Traits
 * HasApiTokens von Sanctum und Passport dieselben Methoden haben und nicht in
 * einem Modell zusammen gehen. Die Methoden hier entsprechen
 * Laravel\Passport\HasApiTokens (Passport 13), ohne die Eigenschaft $accessToken
 * neu zu deklarieren (die kommt aus Sanctums Trait in User).
 */
class McpUser extends User implements OAuthenticatable
{
    protected $table = 'users';

    /** Beziehungen (Kategorie-Rechte, Login-Protokoll) laufen über user_id, nicht mcp_user_id. */
    public function getForeignKey()
    {
        return 'user_id';
    }

    public function getMorphClass()
    {
        return User::class;
    }

    public function oauthApps(): MorphMany
    {
        return $this->morphMany(Passport::clientModel(), 'owner');
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(Passport::tokenModel(), 'user_id', $this->getAuthIdentifierName())
            ->where(function (Builder $query): void {
                $query->whereHas('client', function (Builder $query): void {
                    $query->where(function (Builder $query): void {
                        $provider = $this->getProviderName();

                        $query->when($provider === config('auth.guards.api.provider'), function (Builder $query): void {
                            $query->orWhereNull('provider');
                        })->orWhere('provider', $provider);
                    });
                });
            });
    }

    public function currentAccessToken(): ?ScopeAuthorizable
    {
        return $this->accessToken instanceof ScopeAuthorizable ? $this->accessToken : null;
    }

    public function token(): ?ScopeAuthorizable
    {
        return $this->currentAccessToken();
    }

    public function tokenCan(string $scope): bool
    {
        return (bool) $this->currentAccessToken()?->can($scope);
    }

    public function tokenCant(string $scope): bool
    {
        return ! $this->tokenCan($scope);
    }

    public function createToken(string $name, array $scopes = [], ?DateTimeInterface $expiresAt = null): PersonalAccessTokenResult
    {
        return app(PersonalAccessTokenFactory::class)->make(
            $this->getAuthIdentifier(), $name, $scopes, $this->getProviderName()
        );
    }

    public function getProviderName(): string
    {
        $providers = collect(config('auth.guards'))->where('driver', 'passport')->pluck('provider')->all();

        foreach (config('auth.providers') as $provider => $config) {
            if (in_array($provider, $providers) && $config['driver'] === 'eloquent' && is_a($this, $config['model'])) {
                return $provider;
            }
        }

        throw new LogicException('Kein Passport-Provider für '.static::class.' konfiguriert.');
    }

    public function withAccessToken($accessToken): static
    {
        $this->accessToken = $accessToken;

        return $this;
    }
}
