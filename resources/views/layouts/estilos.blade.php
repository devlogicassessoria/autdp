<style>
    :root { --fundo:#f6f7f9; --texto:#1d2330; --suave:#5d6677; --borda:#d9dde4; --cartao:#fff; --azul:#1f5fbf; --verde:#1d7a46; --vermelho:#b42318; --amarelo:#8a5a00; }
    * { box-sizing: border-box; }
    body { margin:0; font: 15px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background:var(--fundo); color:var(--texto); }
    .topo { display:flex; gap:24px; align-items:center; padding:12px 24px; background:var(--cartao); border-bottom:1px solid var(--borda); }
    .topo nav a { color:var(--texto); text-decoration:none; font-weight:500; }
    .sair { margin-left:auto; display:flex; gap:12px; align-items:center; color:var(--suave); }
    main { max-width:1100px; margin:24px auto; padding:0 16px; }
    h1 { font-size:22px; margin:0 0 16px; }
    h2 { font-size:17px; margin:0 0 12px; }
    .cartao { background:var(--cartao); border:1px solid var(--borda); border-radius:8px; padding:16px 20px; margin-bottom:16px; }
    table { width:100%; border-collapse:collapse; }
    th, td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--borda); vertical-align:top; }
    th { font-size:13px; color:var(--suave); font-weight:600; }
    td.num, th.num { text-align:right; font-variant-numeric: tabular-nums; }
    .selo { display:inline-block; padding:2px 8px; border-radius:999px; font-size:12px; font-weight:600; }
    .selo.aberta { background:#e6f4ec; color:var(--verde); }
    .selo.fechada { background:#eceef2; color:var(--suave); }
    .atraso { color:var(--vermelho); font-weight:600; }
    button, .botao { font:inherit; padding:7px 14px; border-radius:6px; border:1px solid var(--azul); background:var(--azul); color:#fff; cursor:pointer; }
    button.secundario, .botao.secundario { background:#fff; color:var(--azul); }
    .botao { display:inline-block; text-decoration:none; font-size:14px; padding:5px 12px; }
    button.perigo { border-color:var(--vermelho); background:var(--vermelho); }
    button.link { border:0; background:none; color:var(--azul); padding:0; }
    button:disabled { opacity:.5; cursor:not-allowed; }
    form.inline { display:inline; margin:0; }
    .acoes { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
    .aviso { padding:10px 14px; border-radius:6px; margin-bottom:12px; }
    .aviso.erro { background:#fdecea; color:var(--vermelho); }
    .aviso.ok { background:#e6f4ec; color:var(--verde); }
    .aviso.atencao { background:#fff4e0; color:var(--amarelo); }
    .lista { max-height:180px; overflow:auto; margin:4px 0 12px; padding-left:18px; color:var(--suave); }
    .grade { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:12px; margin-bottom:12px; }
    .grade div { background:var(--fundo); border-radius:6px; padding:10px 12px; }
    .grade b { display:block; font-size:22px; }
    label { display:block; font-weight:500; margin-bottom:4px; }
    input[type=email], input[type=password], textarea { width:100%; font:inherit; padding:8px 10px; border:1px solid var(--borda); border-radius:6px; }
    .erro-campo { color:var(--vermelho); font-size:13px; margin-top:4px; }
    .login { max-width:380px; margin:64px auto; }
    .login .campo { margin-bottom:14px; }
    .suave { color:var(--suave); }
    .cabecalho { display:flex; gap:16px; align-items:center; flex-wrap:wrap; margin-bottom:16px; }
    .cabecalho h1 { margin:0; }
    select, input[type=search], input[type=text], input[type=date] { font:inherit; padding:6px 8px; border:1px solid var(--borda); border-radius:6px; background:#fff; }
    .filtros { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
    .filtros input[type=search] { flex:1 1 220px; }
    .totais { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
    .total { background:var(--cartao); color:var(--texto); border:1px solid var(--borda); text-align:left; font-size:13px; }
    .total b { display:block; font-size:20px; }
    a.total, div.total { text-decoration:none; padding:7px 14px; border-radius:6px; min-width:120px; }
    .legenda { display:flex; gap:12px; flex-wrap:wrap; font-size:12px; color:var(--suave); margin-bottom:8px; }
    .legenda i { display:inline-block; width:10px; height:10px; border-radius:2px; margin-right:4px; vertical-align:middle; }
    .barra { display:flex; height:12px; border-radius:6px; overflow:hidden; background:#eceef2; }
    .barra span { display:block; height:100%; }
    .barra .s-concluida, .legenda .s-concluida { background:var(--verde); }
    .barra .s-em_andamento, .legenda .s-em_andamento { background:var(--azul); }
    .barra .s-aguardando_documentacao, .legenda .s-aguardando_documentacao { background:#d99a1e; }
    .barra .s-pendente, .legenda .s-pendente { background:#b8bfcc; }
    .barra .s-suspensa, .legenda .s-suspensa { background:#7a5bb0; }
    .barra .s-em_atraso, .legenda .s-em_atraso { background:var(--vermelho); }
    h2.mes { margin:16px 0 8px; text-transform:capitalize; }
    table.calendario { table-layout:fixed; min-width:640px; }
    table.calendario th { text-align:center; }
    table.calendario td { height:72px; padding:4px; border:1px solid var(--borda); font-size:12px; }
    table.calendario td b { display:block; font-size:13px; }
    table.calendario td small { display:block; font-size:10px; }
    table.calendario td.nao-util { background:#f0f1f4; color:#8b93a1; }
    table.calendario td.vazio { border:0; }
    table.calendario td.hoje { outline:2px solid var(--azul); outline-offset:-2px; }
    .ev { display:block; margin-top:2px; padding:1px 4px; border-radius:4px; font-size:11px; font-weight:600; text-decoration:none; background:#e3edfb; color:var(--azul); }
    span.ev { display:inline-block; }
    .ev-ok { background:#e6f4ec; color:var(--verde); }
    .ev-atraso { background:#fdecea; color:var(--vermelho); }
    tr.clicavel { cursor:pointer; }
    tr.clicavel:hover, tr.selecionada { background:#f3f7fd; }
    .s-abertas, .s-sem_prazo { background:var(--cartao); }
    .sino { margin-left:auto; position:relative; }
    .sino + .sair { margin-left:0; }
    .sino summary { list-style:none; cursor:pointer; font-size:18px; }
    .sino summary::-webkit-details-marker { display:none; }
    .sino .contador { display:inline-block; min-width:18px; padding:0 5px; border-radius:999px; background:var(--vermelho); color:#fff; font-size:11px; font-weight:700; vertical-align:top; }
    .sino-lista { position:absolute; right:0; top:28px; width:min(360px, 90vw); background:var(--cartao); border:1px solid var(--borda); border-radius:8px; box-shadow:0 8px 24px rgba(0,0,0,.12); padding:12px; z-index:20; }
    .sino-lista a { display:block; padding:6px 0; border-bottom:1px solid var(--borda); color:var(--texto); text-decoration:none; font-size:13px; }
    .sino-lista small { display:block; }
    tr.linha-atraso { background:#fff6f5; }
    td.acoes-linha { white-space:nowrap; }
    td.acoes-linha > * { display:block; margin-bottom:4px; }
    .total.ativo { outline:2px solid var(--azul); }
    .rolagem { overflow-x:auto; }
    table.quadro td, table.quadro th { padding:4px 6px; }
    table.quadro td.empresa { min-width:220px; max-width:320px; }
    .empresa .suave { display:block; font-size:12px; }
    .celula { display:block; width:100%; min-width:92px; text-align:left; padding:4px 8px; border-radius:6px; border:1px solid transparent; font-size:13px; line-height:1.25; color:var(--texto); background:#eceef2; }
    .celula small { display:block; color:var(--suave); font-size:11px; }
    .celula.apagada { opacity:.3; }
    .celula.selecionada { border-color:var(--azul); box-shadow:0 0 0 1px var(--azul); }
    .s-pendente { background:#eceef2; color:var(--texto); }
    .s-em_andamento { background:#e3edfb; color:var(--azul); }
    .s-aguardando_documentacao, .s-aguardando_validacao { background:#fff4e0; color:var(--amarelo); }
    .s-concluida { background:#e6f4ec; color:var(--verde); }
    .s-suspensa { background:#efe9f7; color:#5b3a8c; }
    .s-nao_aplicavel { background:transparent; color:#9aa1ad; }
    .s-em_atraso { background:#fdecea; color:var(--vermelho); font-weight:600; }
    .painel { position:fixed; top:0; right:0; bottom:0; width:min(440px, 100vw); overflow-y:auto; background:var(--cartao); border-left:1px solid var(--borda); box-shadow:-8px 0 24px rgba(0,0,0,.08); padding:16px 20px; z-index:10; }
    .painel-topo { display:flex; justify-content:space-between; gap:12px; margin-bottom:8px; }
    .painel h2 { font-size:15px; margin:16px 0 8px; }
    .painel label { margin-top:10px; }
    .painel select, .painel input[type=text], .painel input[type=date] { width:100%; }
    .painel fieldset { border:0; padding:0; margin:0; }
    .painel .opcao { font-weight:400; }
    .painel .bloco { background:var(--fundo); border-radius:6px; padding:4px 12px 10px; margin-top:10px; }
    .etapas, .historico { list-style:none; padding:0; margin:0; }
    .etapas li { padding:4px 0; border-bottom:1px solid var(--borda); }
    .etapas label { margin:0; font-weight:400; }
    .etapas small { display:block; margin-left:22px; }
    .historico li { padding:6px 0; border-bottom:1px solid var(--borda); font-size:13px; }
    @media (max-width: 640px) { table.competencias th:nth-child(n+5), table.competencias td:nth-child(n+5) { display:none; } }
</style>
