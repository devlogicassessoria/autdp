---
name: abrir-fechar-competencia
description: Regras e implementação de abrir, fechar e reabrir competência no Logic DP (geração dos registros por empresa × serviço, congelamento, permissões e histórico). Use ao mexer no ciclo mensal.
---

# Ciclo da competência

Regras: `docs/regras-negocio.md` §2, §3 e §6. Só o **gerente** executa estas ações (Policy).

## Abrir (`App\Domain\Competencias\AbrirCompetencia`)
Entrada: mês de referência (1º dia). Em **uma transação**:
1. Falhar se já existir. A competência nova é sempre a seguinte à última (ou a atual, se for a primeira).
2. Empresas elegíveis: `ativo` e `inicio_competencia <= ref` e (`saida_competencia IS NULL OR saida_competencia >= ref`).
3. Para cada empresa × serviço que exista nessa competência (`mes_competencia` nulo ou igual ao mês):
   - aplicável se `tipo_folha` ∈ `tipos_aplicaveis` e não houver exceção em `dp.empresa_servico_excecoes`;
   - criar `dp.registros` com `status = 'pendente'` ou `'nao_aplicavel'`, `prazo_base` e `prazo` (skill `regras-prazos-dp`), `responsavel_id = analista_id`;
   - criar `dp.registro_etapas` conforme o tipo de folha (etapas específicas do tipo substituem as gerais).
4. Inserção em lote (blocos de 500).
5. Histórico `competencia/abertura` com os totais.

Antes de confirmar, a tela mostra quantas empresas entram, quem entrou e quem saiu em relação à competência anterior e quantas estão marcadas para revisar.

## Fechar
1. Avisar quantas atividades não estão concluídas (pode fechar mesmo assim, com confirmação).
2. Gravar `status = 'fechada'`, `fechada_em`, `fechada_por`.
3. A partir daí, escrita em registros dessa competência é negada pela Policy **e** por trigger no banco (`dp.bloquear_competencia_fechada`).
4. Gerar o Excel da competência como cópia de segurança.

## Reabrir
Só gerente, com justificativa obrigatória gravada no histórico.

## Recalcular prazos
Quando a gerência altera feriados, recalcular `prazo` dos registros **das competências abertas** ainda não concluídos. Nunca recalcular competência fechada.

## Testes
- Abertura de 11/2026 com carteira de teste: nº de registros = empresas elegíveis × serviços da competência (aplicáveis + não aplicáveis); 13º só em 11 e 12.
- Empresa com exceção de DCTFWeb → registro `nao_aplicavel`.
- Fechar → update falha (Policy e trigger).
- Abrir a mesma competência duas vezes → erro.
