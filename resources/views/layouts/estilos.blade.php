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
    button.secundario { background:#fff; color:var(--azul); }
    button.perigo { border-color:var(--vermelho); background:var(--vermelho); }
    button.link { border:0; background:none; color:var(--azul); padding:0; }
    button:disabled { opacity:.5; cursor:not-allowed; }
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
    @media (max-width: 640px) { th:nth-child(n+5), td:nth-child(n+5) { display:none; } }
</style>
