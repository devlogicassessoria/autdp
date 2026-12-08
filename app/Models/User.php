<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Usuário do sistema (usuarios). Papel: gerente, colaborador, auditor (08/12/2026) ou visualizador.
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

    /** Confere o que foi revisado nas empresas de que é auditor: marca "Auditado" e devolve; não edita (08/12/2026). */
    public const PAPEL_AUDITOR = 'auditor';

    public const PAPEL_VISUALIZADOR = 'visualizador';

    public const PAPEIS = [self::PAPEL_GERENTE, self::PAPEL_COLABORADOR, self::PAPEL_AUDITOR, self::PAPEL_VISUALIZADOR];

    /** Nomes dos cargos na tela. */
    public const ROTULOS_PAPEL = [
        self::PAPEL_GERENTE => 'Gerente',
        self::PAPEL_COLABORADOR => 'Colaborador',
        self::PAPEL_AUDITOR => 'Auditor',
        self::PAPEL_VISUALIZADOR => 'Visualizador',
    ];

    protected $table = 'usuarios';

    /** Mesmos defaults de usuarios: sem isso, um usuário recém-criado fica com ativo = null em memória. */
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

    public function isAuditor(): bool
    {
        return $this->papel === self::PAPEL_AUDITOR;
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
