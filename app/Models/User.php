<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Usuário do sistema (dp.usuarios). Papel: gerente, colaborador ou visualizador.
 *
 * @property int $id
 * @property string $nome
 * @property string $email
 * @property string $papel
 * @property bool $analista
 * @property bool $ativo
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const PAPEL_GERENTE = 'gerente';

    public const PAPEL_COLABORADOR = 'colaborador';

    public const PAPEL_VISUALIZADOR = 'visualizador';

    protected $table = 'dp.usuarios';

    /** Mesmos defaults de dp.usuarios: sem isso, um usuário recém-criado fica com ativo = null em memória. */
    protected $attributes = [
        'papel' => self::PAPEL_COLABORADOR,
        'analista' => true,
        'ativo' => true,
        'deve_trocar_senha' => false,
    ];

    protected $fillable = ['nome', 'email', 'papel', 'analista', 'ativo', 'password', 'deve_trocar_senha'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'analista' => 'boolean',
            'ativo' => 'boolean',
            'deve_trocar_senha' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function isGerente(): bool
    {
        return $this->papel === self::PAPEL_GERENTE;
    }

    public function podeEditar(): bool
    {
        return in_array($this->papel, [self::PAPEL_GERENTE, self::PAPEL_COLABORADOR], true);
    }

    /** @return HasMany<Empresa, $this> */
    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class, 'analista_id');
    }
}
