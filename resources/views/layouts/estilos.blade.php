<style>
    /* Identidade: azul-marinho da logo Logic + dourado de destaque (protótipo "Fechamento DP — Logic"). */
    :root {
        --fundo:#f3f5f8; --cartao:#fff; --texto:#14213d; --suave:#5b6475; --mudo:#8a94a6; --borda:#e3e8ef; --linha:#eef1f5;
        --marinho:#0f1b35; --marinho2:#1d3461; --dourado:#c99a2e;
        --azul:#2563eb; --verde:#1f9d55; --vermelho:#c53030; --amarelo:#b7791f; --roxo:#7c3aed;
        --raio:10px; --sombra:0 1px 2px rgba(15,27,53,.04);
    }
    * { box-sizing:border-box; }
    html { -webkit-text-size-adjust:100%; }
    body { margin:0; font:14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background:var(--fundo); color:var(--texto); }
    a { color:var(--marinho2); }
    a:hover { color:var(--azul); }
    h1 { font-size:20px; margin:0; color:var(--marinho); letter-spacing:-.2px; }
    h2 { font-size:14px; margin:0 0 12px; color:var(--marinho); }
    h2 .suave { font-weight:400; }
    .suave { color:var(--suave); }
    small.suave, .pequeno { font-size:12px; }
    .atraso { color:var(--vermelho); font-weight:600; }

    /* ---------- Topo e abas ---------- */
    .topo { background:var(--marinho); color:#fff; position:sticky; top:0; z-index:30; }
    .topo-in, .abas-in, main { max-width:1440px; margin:0 auto; padding-left:20px; padding-right:20px; }
    .topo-in { display:flex; align-items:center; gap:16px; height:56px; }
    .marca { display:flex; align-items:center; gap:12px; text-decoration:none; color:#fff; }
    .marca:hover { color:#fff; }
    .marca img { height:28px; width:auto; display:block; }
    .marca span { font-size:13px; opacity:.75; padding-left:12px; border-left:1px solid rgba(255,255,255,.25); white-space:nowrap; }
    .topo-dir { margin-left:auto; display:flex; align-items:center; gap:6px; }
    .abas { background:var(--cartao); border-bottom:1px solid var(--borda); position:sticky; top:56px; z-index:29; }
    .abas-in { display:flex; gap:2px; overflow-x:auto; scrollbar-width:none; }
    .abas a { padding:12px 14px 10px; color:var(--suave); text-decoration:none; font-weight:500; white-space:nowrap; border-bottom:2px solid transparent; }
    .abas a:hover { color:var(--marinho); }
    .abas a.ativa { color:var(--marinho); font-weight:600; border-bottom-color:var(--dourado); }

    /* Menus do topo (sino e usuário) */
    .menu { position:relative; }
    .menu > summary { list-style:none; cursor:pointer; display:flex; align-items:center; gap:8px; padding:6px 10px; border-radius:8px; color:#fff; user-select:none; }
    .menu > summary::-webkit-details-marker { display:none; }
    .menu > summary:hover, .menu[open] > summary { background:rgba(255,255,255,.1); }
    .menu-lista { position:absolute; right:0; top:calc(100% + 6px); width:min(340px, 92vw); background:var(--cartao); color:var(--texto); border:1px solid var(--borda); border-radius:var(--raio); box-shadow:0 12px 32px rgba(15,27,53,.16); padding:8px; z-index:40; }
    .menu-lista .titulo { padding:6px 8px 8px; font-weight:600; border-bottom:1px solid var(--linha); margin-bottom:4px; }
    .menu-lista a, .menu-lista button.item { display:block; width:100%; text-align:left; padding:8px; border-radius:6px; color:var(--texto); text-decoration:none; font-size:13px; background:none; border:0; cursor:pointer; }
    .menu-lista a:hover, .menu-lista button.item:hover { background:var(--fundo); color:var(--texto); }
    .menu-lista small { display:block; }
    .avatar { width:28px; height:28px; border-radius:50%; background:var(--dourado); color:var(--marinho); display:grid; place-items:center; font-weight:700; font-size:12px; }
    .usuario-nome { font-size:13px; line-height:1.2; text-align:left; }
    .usuario-nome small { display:block; opacity:.7; font-size:11px; }
    .sino .icone { font-size:17px; line-height:1; }
    .contador { display:inline-block; min-width:18px; padding:1px 5px; border-radius:999px; background:var(--vermelho); color:#fff; font-size:11px; font-weight:700; text-align:center; }
    /* Pop-up de alerta do Onvio (canto inferior direito, todas as telas) */
    .alerta-onvio { position:fixed; right:20px; bottom:20px; width:min(380px, calc(100vw - 32px)); z-index:60; background:var(--cartao); color:var(--texto);
        border:1px solid var(--borda); border-left:5px solid var(--dourado); border-radius:var(--raio); box-shadow:0 18px 44px rgba(15,27,53,.28); padding:14px 16px;
        animation:alerta-onvio-entra .25s ease-out; }
    .alerta-onvio-topo { color:var(--marinho); font-size:15px; padding-right:28px; }
    .alerta-onvio > button.fechar { position:absolute; top:10px; right:10px; }
    .alerta-onvio ul { list-style:none; margin:10px 0 12px; padding:0; }
    .alerta-onvio li { padding:6px 0; border-top:1px solid var(--linha); font-size:13px; }
    .alerta-onvio li a { font-weight:600; text-decoration:none; }
    .alerta-onvio li small { display:block; }
    .alerta-onvio .evento { font-weight:600; color:var(--amarelo); }
    .alerta-onvio-acoes { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .alerta-onvio-acoes button.link { font-size:12px; margin-left:auto; }
    @keyframes alerta-onvio-entra { from { transform:translateY(12px); opacity:0; } to { transform:none; opacity:1; } }
    @media (prefers-reduced-motion: reduce) { .alerta-onvio { animation:none; } }

    /* ---------- Página ---------- */
    main { padding-top:20px; padding-bottom:40px; }
    .cabecalho { display:flex; gap:10px 12px; align-items:center; flex-wrap:wrap; margin-bottom:16px; }
    .cabecalho h1 { margin-right:8px; }
    .cabecalho .direita { margin-left:auto; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    /* Ajuda "?" (instruções fora da tela; texto completo em docs/manual-usuario.md). */
    .ajuda { position:relative; display:inline-flex; vertical-align:middle; }
    .ajuda-botao { list-style:none; display:inline-flex; align-items:center; justify-content:center; width:22px; height:22px;
        border-radius:50%; border:1px solid var(--borda); background:var(--cartao); color:var(--suave); font-size:13px;
        font-weight:700; line-height:1; cursor:pointer; user-select:none; }
    .ajuda-botao::-webkit-details-marker { display:none; }
    .ajuda-botao:hover, .ajuda[open] > .ajuda-botao { color:var(--marinho); border-color:var(--marinho2); }
    .ajuda-janela { position:absolute; top:28px; left:0; z-index:40; width:min(440px, 86vw); background:var(--cartao);
        border:1px solid var(--borda); border-radius:var(--raio); box-shadow:0 8px 24px rgba(15,27,53,.14); padding:12px 14px;
        font-size:13px; font-weight:400; color:var(--texto); text-align:left; }
    .ajuda-topo { display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px; color:var(--marinho); }
    .ajuda-texto p { margin:0 0 8px; }
    .ajuda-texto ul { margin:0 0 8px; padding-left:18px; }
    .ajuda-texto li { margin-bottom:4px; }
    .cartao { background:var(--cartao); border:1px solid var(--borda); border-radius:var(--raio); padding:16px 18px; margin-bottom:16px; box-shadow:var(--sombra); }
    .cartao-topo { display:flex; align-items:baseline; gap:8px 12px; flex-wrap:wrap; margin-bottom:12px; }
    .cartao-topo h2 { margin:0; }
    .cartao-topo .direita { margin-left:auto; }
    .cartao.tabela { padding:0; overflow:hidden; }
    .cartao.tabela .cartao-topo { padding:12px 16px 0; }
    .colunas { display:grid; gap:16px; grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .colunas > .cartao { margin-bottom:0; }
    .colunas + .cartao, .colunas + .colunas { margin-top:16px; }
    @media (max-width: 1000px) { .colunas { grid-template-columns:1fr; } }

    /* ---------- Botões e campos ---------- */
    button, .botao { font:inherit; font-size:13px; font-weight:500; padding:7px 14px; border-radius:7px; border:1px solid var(--marinho); background:var(--marinho); color:#fff; cursor:pointer; line-height:1.3; }
    button:hover, .botao:hover { background:var(--marinho2); border-color:var(--marinho2); color:#fff; }
    button.secundario, .botao.secundario { background:var(--cartao); color:var(--marinho); border-color:var(--borda); }
    button.secundario:hover, .botao.secundario:hover { border-color:var(--marinho2); background:var(--cartao); color:var(--marinho); }
    button.perigo { border-color:var(--vermelho); background:var(--vermelho); }
    button.link { border:0; background:none; color:var(--marinho2); padding:0; }
    button.link:hover { background:none; color:var(--azul); }
    button.fechar { border:0; background:none; color:var(--suave); font-size:18px; padding:2px 6px; line-height:1; }
    button.fechar:hover { background:var(--fundo); color:var(--texto); }
    .botao { display:inline-block; text-decoration:none; }
    .pequeno-btn, button.pequeno-btn, .botao.pequeno-btn { padding:4px 10px; font-size:12px; }
    button:disabled { opacity:.45; cursor:not-allowed; }
    form.inline { display:inline; margin:0; }
    .acoes { display:flex; gap:8px; flex-wrap:wrap; margin-top:14px; align-items:center; }
    label { display:block; font-weight:500; font-size:12px; color:var(--suave); margin-bottom:4px; }
    label.opcao { font-size:13px; color:var(--texto); font-weight:400; display:flex; gap:8px; align-items:flex-start; margin:8px 0 0; }
    label.opcao input { margin-top:2px; }
    input[type=email], input[type=password], input[type=search], input[type=text], input[type=date], input[type=month], select, textarea {
        font:inherit; font-size:13px; padding:7px 10px; border:1px solid var(--borda); border-radius:7px; background:#fff; color:var(--texto); }
    input[type=email], input[type=password], textarea { width:100%; }
    input:focus, select:focus, textarea:focus, button:focus-visible, a:focus-visible { outline:2px solid rgba(37,99,235,.35); outline-offset:1px; border-color:var(--azul); }
    .erro-campo { color:var(--vermelho); font-size:12px; margin-top:4px; }

    /* ---------- Avisos ---------- */
    .aviso { padding:10px 14px; border-radius:8px; margin-bottom:12px; font-size:13px; border:1px solid transparent; }
    .aviso.erro { background:#fde8e8; color:#8a2020; border-color:#f8cfcf; }
    .aviso.ok { background:#e3f5ea; color:#1f6f3f; border-color:#c6ead4; }
    .aviso.atencao { background:#fdf3dc; color:#7a5212; border-color:#f4e2b4; }
    .aviso.info { background:#e6eefc; color:#1e3a8a; border-color:#cddcf8; }
    .lista { max-height:180px; overflow:auto; margin:4px 0 12px; padding-left:18px; color:var(--suave); }

    /* ---------- Situações (uma cor por status) ---------- */
    .s-pendente { --c:#64748b; --cf:#eef1f5; }
    .s-em_andamento { --c:var(--azul); --cf:#e6eefc; }
    .s-aguardando_documentacao, .s-aguardando_validacao, .s-sem_prazo { --c:var(--amarelo); --cf:#fdf3dc; }
    .s-revisao_interna { --c:#0e7490; --cf:#e0f2f7; }
    .s-concluida { --c:var(--verde); --cf:#e3f5ea; }
    .s-suspensa { --c:var(--roxo); --cf:#efe9fd; }
    .s-nao_aplicavel { --c:#a0aec0; --cf:transparent; }
    .s-em_atraso { --c:var(--vermelho); --cf:#fde8e8; }
    .s-abertas { --c:var(--marinho); --cf:#eef1f5; }
    .selo { display:inline-block; padding:2px 8px; border-radius:6px; font-size:12px; font-weight:600; white-space:nowrap; background:var(--cf, #eef1f5); color:var(--c, var(--suave)); }
    .selo.aberta { background:#e3f5ea; color:#1f6f3f; }
    .selo.fechada { background:#eef1f5; color:var(--suave); }

    /* Indicadores (cartões de número) — clicáveis filtram a tela */
    .totais { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:10px; margin-bottom:16px; }
    .total { display:block; text-align:left; background:var(--cartao); color:var(--suave); border:1px solid var(--borda); border-left:3px solid var(--c, var(--borda));
        border-radius:var(--raio); padding:10px 14px; font-size:12px; font-weight:500; text-decoration:none; box-shadow:var(--sombra); }
    .total b { display:block; font-size:22px; line-height:1.2; font-weight:700; color:var(--c, var(--texto)); margin-bottom:2px; }
    a.total:hover, button.total:hover { background:var(--cartao); color:var(--texto); border-color:var(--c, var(--marinho2)); border-left-width:3px; }
    /* Contador que está filtrando: contorno forte + fundo, distinto do hover. */
    .total.ativo, button.total.ativo:hover { box-shadow:0 0 0 2px var(--c, var(--marinho2)); border-color:var(--c, var(--marinho2));
        background:var(--cf, #eef3fb); color:var(--texto); }

    /* Barras de andamento */
    .legenda { display:flex; gap:12px; flex-wrap:wrap; font-size:12px; color:var(--suave); }
    .legenda i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:5px; vertical-align:-1px; background:var(--c); }
    .barra { display:flex; height:10px; border-radius:5px; overflow:hidden; background:var(--linha); min-width:120px; }
    .barra span { display:block; height:100%; background:var(--c); }
    .barra .s-pendente, .legenda .s-pendente { background:#cbd5e1; }

    /* ---------- Tabelas ---------- */
    table { width:100%; border-collapse:collapse; }
    th, td { text-align:left; padding:9px 12px; border-bottom:1px solid var(--linha); vertical-align:middle; }
    th { font-size:11px; color:var(--suave); font-weight:600; text-transform:uppercase; letter-spacing:.35px; background:#fafbfc; white-space:nowrap; }
    tbody tr:last-child td { border-bottom:0; }
    tbody tr:hover { background:#fafcff; }
    td.num, th.num { text-align:right; font-variant-numeric:tabular-nums; }
    td small { display:block; }
    .rolagem { overflow:auto; }
    .rolagem.alta { max-height:calc(100vh - 230px); }
    .rolagem.alta thead th { position:sticky; top:0; z-index:2; }
    .contagem { padding:10px 16px; font-size:12px; color:var(--suave); border-bottom:1px solid var(--linha); display:flex; gap:12px; flex-wrap:wrap; align-items:center; }
    .contagem .direita { margin-left:auto; display:flex; gap:6px; }
    .vazio { padding:28px 16px; text-align:center; color:var(--mudo); }
    tr.clicavel { cursor:pointer; }
    tr.clicavel:hover { background:#f6f9ff; }
    /* Linha aberta no painel: fundo mais forte que o hover e marca à esquerda. */
    tr.selecionada, tr.selecionada:hover { background:#e3ecfb; }
    tr.selecionada > td:first-child { box-shadow:inset 3px 0 0 var(--marinho2); }
    tr.linha-atraso { background:#fff8f7; }
    td.acoes-linha { white-space:nowrap; }
    td.acoes-linha .grupo { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
    .nome-empresa { display:block; max-width:340px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    /* Conferência com o Acessórias: colunas agrupadas pela origem */
    table.conferencia tr.grupos th { text-align:center; position:static; }
    table.conferencia .grupo-acs, table.conferencia .grupo-conf { border-left:2px solid var(--borda); }
    table.conferencia td .selo { margin:1px 2px 1px 0; }
    table.conferencia td.visualizacao { min-width:220px; }
    table.conferencia .entrega-acs small { display:block; }
    table.conferencia .entrega-acs + .entrega-acs { margin-top:6px; padding-top:6px; border-top:1px dashed var(--borda); }
    table.conferencia ol.linha-do-tempo { margin:4px 0 0; padding-left:18px; font-size:.85em; }
    table.conferencia ol.linha-do-tempo time { font-variant-numeric:tabular-nums; }
    [x-cloak] { display:none !important; }

    /* Filtros */
    .filtros { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:12px; }
    .filtros input[type=search] { flex:1 1 240px; min-width:200px; }
    .filtros select { max-width:220px; }
    /* Filtro de várias escolhas (situação): menu com caixas */
    .multi { position:relative; }
    .multi > summary { list-style:none; cursor:pointer; font-size:13px; padding:7px 28px 7px 10px; border:1px solid var(--borda); border-radius:7px; background:#fff;
        color:var(--texto); white-space:nowrap; max-width:260px; overflow:hidden; text-overflow:ellipsis; position:relative; }
    .multi > summary::-webkit-details-marker { display:none; }
    .multi > summary::after { content:"▾"; position:absolute; right:10px; top:50%; transform:translateY(-50%); color:var(--suave); }
    .multi > summary:focus-visible { outline:2px solid rgba(37,99,235,.35); outline-offset:1px; border-color:var(--azul); }
    .multi[open] > summary { border-color:var(--azul); }
    .multi-opcoes { position:absolute; z-index:20; top:calc(100% + 4px); left:0; min-width:250px; background:#fff; border:1px solid var(--borda);
        border-radius:8px; box-shadow:0 6px 18px rgba(15,27,53,.12); padding:6px 12px 10px; }
    .multi-opcoes label.opcao { margin:6px 0 0; align-items:center; cursor:pointer; }
    .multi-opcoes label.opcao input { margin-top:0; }
    .multi-opcoes .marcador { display:inline-block; width:9px; height:9px; border-radius:2px; background:var(--c, var(--borda)); flex:none; }
    .multi-opcoes small { display:block; margin-top:8px; }
    /* Filtros avançados por condição (02/12/2026) */
    .avancados { margin:-4px 0 12px; }
    .avancados > summary { display:inline-flex; gap:6px; align-items:center; cursor:pointer; font-size:13px; font-weight:600; color:var(--marinho2);
        padding:6px 10px; border:1px solid var(--borda); border-radius:7px; background:#fff; list-style:none; }
    .avancados > summary::-webkit-details-marker { display:none; }
    .avancados > summary::before { content:"▸"; color:var(--suave); }
    .avancados[open] > summary::before { content:"▾"; }
    .avancados > summary:focus-visible { outline:2px solid rgba(37,99,235,.35); outline-offset:1px; border-color:var(--azul); }
    .avancados-corpo { margin-top:6px; background:#fff; border:1px solid var(--borda); border-radius:var(--raio); padding:10px 12px; }
    .avancados-corpo .aplicadas { margin:0 0 8px; display:flex; gap:6px; flex-wrap:wrap; align-items:center; font-size:12px; }
    .avancados-corpo .condicao { display:flex; gap:6px; flex-wrap:wrap; align-items:center; padding:6px 0; border-bottom:1px dashed var(--linha); }
    .avancados-corpo .condicao .e { width:14px; font-size:12px; }
    .avancados-corpo .condicao select { max-width:240px; }
    .avancados-corpo .condicao input.lista { min-width:260px; flex:1 1 260px; }
    .avancados-corpo .caixas { display:flex; flex-wrap:wrap; gap:2px 12px; max-height:130px; overflow:auto; padding:2px 6px; border:1px solid var(--linha); border-radius:7px; }
    .avancados-corpo .caixas label.opcao { margin:2px 0; align-items:center; font-weight:400; }
    .avancados-corpo .acoes { display:flex; gap:6px; margin:8px 0 6px; }
    /* Cabeçalho ordenável */
    th button.ordenar { all:unset; cursor:pointer; display:inline-flex; gap:4px; align-items:center; font:inherit; color:inherit; text-transform:inherit; letter-spacing:inherit; }
    th button.ordenar:hover, th button.ordenar.ativo { color:var(--marinho2); }
    th button.ordenar:focus-visible { outline:2px solid rgba(37,99,235,.35); outline-offset:2px; border-radius:3px; }
    th button.ordenar .seta { font-size:9px; min-width:8px; }
    th .ordenar-grupo { display:flex; gap:10px; flex-wrap:wrap; }

    /* Quadro de rotinas (empresa × serviço) */
    table.quadro th, table.quadro td { padding:5px 6px; }
    table.quadro th:first-child, table.quadro td.empresa { position:sticky; left:0; z-index:1; background:var(--cartao); }
    table.quadro thead th:first-child { z-index:3; background:#fafbfc; }
    table.quadro tbody tr:hover td.empresa { background:#fafcff; }
    table.quadro td.empresa { min-width:240px; max-width:320px; padding-left:16px; box-shadow:1px 0 0 var(--linha); }
    table.quadro td.empresa .cod { color:var(--mudo); font-size:12px; font-variant-numeric:tabular-nums; margin-right:4px; }
    .empresa .suave { display:block; font-size:11px; }
    .celula { display:block; width:100%; min-width:96px; text-align:left; padding:5px 8px; border-radius:7px; border:1px solid transparent; font-size:12px; font-weight:600; line-height:1.25;
        background:var(--cf, #eef1f5); color:var(--c, var(--texto)); }
    .celula:hover { background:var(--cf, #eef1f5); color:var(--c); border-color:rgba(15,27,53,.18); }
    .celula small { display:block; color:var(--suave); font-size:11px; font-weight:400; }
    .celula.s-nao_aplicavel { text-align:center; font-weight:400; }
    .celula.apagada { opacity:.3; }
    .celula.atrasada { position:relative; }
    .alerta-atraso { padding:1px 6px; border-radius:999px; background:var(--vermelho); color:#fff; font-size:10px; font-weight:700; line-height:1.4; white-space:nowrap; }
    .celula .alerta-atraso { position:absolute; top:4px; right:5px; }
    .resumo .alerta-atraso { margin-left:auto; align-self:flex-start; }
    .celula.sem-registro { cursor:default; color:var(--mudo); }

    /* ---------- Equipe (visibilidade por serviço) ---------- */
    .grupo-visibilidade { border:1px solid var(--linha); border-radius:8px; padding:10px 12px; margin:0 0 12px; }
    .grupo-visibilidade h2 { margin:0 0 6px; }
    .aplicar-grupo { display:flex; flex-wrap:wrap; gap:6px; align-items:center; font-size:12px; margin-bottom:8px; }
    .linha-visibilidade { display:grid; grid-template-columns:1fr 210px; gap:8px; align-items:center; padding:4px 0; }
    .linha-visibilidade label { margin:0; font-size:13px; }
    tr.inativo td { color:var(--mudo); }
    .celula.selecionada, .celula.selecionada:hover { border-color:var(--marinho2); box-shadow:0 0 0 2px var(--marinho2); opacity:1; }

    /* ---------- Painel lateral (atividade / solicitação) ---------- */
    .sombra { position:fixed; inset:0; background:rgba(15,27,53,.28); z-index:40; }
    .painel { position:fixed; top:0; right:0; bottom:0; width:min(500px, 100vw); overflow-y:auto; background:var(--cartao); box-shadow:-12px 0 32px rgba(15,27,53,.18); z-index:50; display:flex; flex-direction:column; }
    .painel-topo { position:sticky; top:0; z-index:2; background:var(--cartao); display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:16px 20px 12px; border-bottom:1px solid var(--borda); }
    .painel-topo strong { font-size:15px; color:var(--marinho); }
    .painel-topo .suave { font-size:12px; }
    .painel-corpo { padding:14px 20px 20px; flex:1; }
    .painel h2 { font-size:11px; text-transform:uppercase; letter-spacing:.4px; color:var(--suave); margin:20px 0 8px; padding-top:14px; border-top:1px solid var(--linha); }
    .painel-corpo > h2:first-child { border-top:0; padding-top:0; margin-top:4px; }
    .painel label:not(.opcao) { margin-top:12px; }
    .painel select, .painel input[type=text], .painel input[type=date], .painel input[type=month], .painel textarea { width:100%; }
    .painel fieldset { border:0; padding:0; margin:0; min-width:0; }
    .painel .bloco { background:var(--fundo); border-radius:8px; padding:4px 12px 12px; margin-top:12px; }
    .painel .dupla { display:grid; grid-template-columns:1fr 1fr; gap:0 12px; }
    .confirmacao-fundo { position:fixed; inset:0; z-index:60; background:rgba(15,23,42,.45); display:flex; align-items:center; justify-content:center; padding:16px; }
    .confirmacao-janela { background:var(--cartao); border:1px solid var(--borda); border-radius:12px; box-shadow:0 12px 40px rgba(0,0,0,.25); width:min(480px, 100%); padding:20px; }
    .confirmacao-janela p { margin:10px 0 14px; font-size:14px; }
    .confirmacao-opcoes { display:flex; flex-direction:column; gap:4px; }
    .confirmacao-opcoes small { margin-bottom:10px; font-size:12px; }
    .confirmacao-rodape { display:flex; justify-content:flex-end; border-top:1px solid var(--borda); padding-top:12px; margin-top:4px; }
    .painel .rodape { position:sticky; bottom:0; background:var(--cartao); border-top:1px solid var(--borda); margin:16px -20px 0; padding:12px 20px; display:flex; gap:8px; justify-content:flex-end; }
    .resumo { display:flex; flex-wrap:wrap; gap:6px 14px; align-items:center; font-size:13px; }
    .resumo .suave { font-size:12px; }
    .etapas, .historico { list-style:none; padding:0; margin:0; }
    .etapas li { padding:7px 0; border-bottom:1px solid var(--linha); }
    .etapas li:last-child { border-bottom:0; }
    .etapas label { margin:0; font-weight:400; font-size:13px; color:var(--texto); display:flex; gap:8px; align-items:flex-start; }
    .etapas label input { margin-top:2px; }
    .etapas small { display:block; margin-left:22px; font-size:11px; }
    .etapas.gravando { opacity:.6; cursor:progress; }
    .revisado label.opcao { margin:0; font-size:13px; align-items:center; }
    .revisado small { display:block; margin:2px 0 0 22px; font-size:11px; }
    .revisado.gravando { opacity:.6; cursor:progress; }
    .revisado-info { font-size:12px; margin:12px 0 0; }
    .marca-revisado { color:#0e7490; font-weight:600; white-space:nowrap; }
    .gravando-aviso { font-size:11px; font-weight:400; color:var(--suave); margin-left:6px; }
    .historico li { padding:8px 0 8px 12px; border-left:2px solid var(--borda); margin-left:2px; font-size:13px; }
    .historico small { font-size:11px; }

    /* ---------- Cronograma ---------- */
    .ev { display:block; margin-top:3px; padding:1px 5px; border-radius:4px; font-size:11px; font-weight:600; text-decoration:none; background:#e6eefc; color:var(--azul); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    span.ev { display:inline-block; }
    .ev-ok { background:#e3f5ea; color:var(--verde); }
    .ev-atraso { background:#fde8e8; color:var(--vermelho); }
    .meses { display:grid; gap:16px; grid-template-columns:repeat(auto-fit, minmax(520px, 1fr)); }
    h2.mes { margin:0 0 8px; text-transform:capitalize; }
    table.calendario { table-layout:fixed; min-width:500px; }
    table.calendario th { text-align:center; padding:6px 4px; }
    table.calendario td { height:76px; padding:4px 5px; border:1px solid var(--linha); font-size:12px; vertical-align:top; }
    table.calendario td b { display:block; font-size:12px; color:var(--suave); }
    table.calendario td small { display:block; font-size:10px; }
    table.calendario td.nao-util { background:#f5f6f8; }
    table.calendario td.nao-util b { color:var(--mudo); }
    table.calendario td.vazio { border:0; background:none; }
    table.calendario td.hoje { outline:2px solid var(--dourado); outline-offset:-2px; }
    table.calendario tbody tr:hover { background:none; }

    /* ---------- Listas em abas (Painel) ---------- */
    .guias { display:flex; gap:4px; border-bottom:1px solid var(--borda); padding:0 12px; overflow-x:auto; }
    .guias button { background:none; border:0; border-bottom:2px solid transparent; border-radius:0; color:var(--suave); padding:12px 10px 10px; white-space:nowrap; }
    .guias button:hover { background:none; color:var(--marinho); }
    .guias button.ativa { color:var(--marinho); border-bottom-color:var(--dourado); font-weight:600; }
    .guias .contador { background:#eef1f5; color:var(--suave); }
    .guias .contador.vermelho { background:var(--vermelho); color:#fff; }
    .rodape-lista { padding:10px 16px; font-size:12px; color:var(--suave); border-top:1px solid var(--linha); }

    /* ---------- Competências ---------- */
    .grade { display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:10px; margin-bottom:12px; }
    .grade div { background:var(--fundo); border-radius:8px; padding:10px 12px; font-size:12px; color:var(--suave); }
    .grade b { display:block; font-size:22px; color:var(--texto); }

    /* ---------- Rotinas: alteração em massa ---------- */
    .massa h3 { font-size:13px; margin:14px 0 6px; }
    .massa .colunas { display:grid; grid-template-columns:minmax(260px, 1fr) minmax(300px, 1.2fr); gap:16px 24px; margin-top:8px; }
    .massa .escolha { max-height:360px; overflow:auto; border:1px solid var(--linha); border-radius:8px; padding:4px 10px 8px; }
    .massa .escolha .cod { color:var(--mudo); font-size:12px; font-variant-numeric:tabular-nums; }
    .massa .escolha small { display:block; }
    .massa .acoes { display:flex; gap:8px; flex-wrap:wrap; margin:6px 0 8px; }
    .massa .bloco { background:var(--fundo); border-radius:8px; padding:6px 12px 10px; margin-top:8px; }
    .massa .etapa-massa { display:flex; gap:8px; align-items:center; justify-content:space-between; font-size:13px; padding:3px 0; }
    .massa .etapa-massa select { max-width:140px; }
    .massa .resumo-massa { margin:4px 0 12px; padding-left:18px; font-size:13px; }
    @media (max-width: 900px) { .massa .colunas { grid-template-columns:1fr; } }

    /* ---------- Entrada (login e senha) ---------- */
    body.entrada { background:linear-gradient(160deg, var(--marinho) 0, var(--marinho2) 100%); min-height:100vh; }
    body.entrada main { max-width:none; }
    .login { max-width:400px; margin:9vh auto 0; padding:28px 28px 24px; }
    .login .logo { display:block; height:44px; width:auto; margin:0 auto 6px; }
    .login .sub { text-align:center; color:var(--suave); font-size:13px; margin:0 0 22px; }
    .login h1 { font-size:17px; margin-bottom:16px; }
    .login .campo { margin-bottom:14px; }
    .login button[type=submit] { width:100%; padding:10px; font-size:14px; }

    @media (max-width: 720px) {
        .topo-in, .abas-in, main { padding-left:16px; padding-right:16px; }
        .marca span, .usuario-nome { display:none; }
        .filtros select { max-width:none; flex:1 1 45%; }
        .meses { grid-template-columns:1fr; }
        table.competencias th:nth-child(n+5), table.competencias td:nth-child(n+5) { display:none; }
    }
</style>
