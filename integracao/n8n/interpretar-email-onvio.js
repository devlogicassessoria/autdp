// Nó Code "Interpretar e-mail do Onvio" do fluxo n8n "DP - Notificações do Onvio" (QqI1ukYVbsE3Um0S).
// Versão para o Logic DP (docs/integracao-onvio-n8n.md, "Troca para o endpoint"), feita a partir do código
// que rodava em produção com as Data tables (27/11/2026), sem o casamento com a carteira.
// Só interpreta o e-mail; o casamento com a carteira, a idempotência e o upsert ficam na função
// registrar_evento_onvio(jsonb), chamada pelo endpoint POST /api/integracao/onvio/eventos, que o nó
// HTTP Request seguinte chama com o corpo {{ JSON.stringify($json) }} (um item por chamada).
// Não envia corpo do e-mail nem anexos (podem ter dados pessoais de empregados).
// message_id: mesmo campo do fluxo antigo (messageId do Gmail), para o import das Data tables não duplicar.

const norm = s => String(s || '')
  .normalize('NFD').replace(/[̀-ͯ]/g, '')
  .toUpperCase()
  .replace(/[^A-Z0-9 ]/g, ' ')
  .replace(/\s+/g, ' ').trim();

// Decodifica entidades HTML (&#61; &#39; &amp; &nbsp; &ccedil; ...): o link do Onvio vem como "?id&#61;...".
const NOMEADAS = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', ccedil: 'ç', Ccedil: 'Ç',
  atilde: 'ã', otilde: 'õ', aacute: 'á', eacute: 'é', iacute: 'í', oacute: 'ó', uacute: 'ú',
  acirc: 'â', ecirc: 'ê', ocirc: 'ô', agrave: 'à', ordm: 'º', ordf: 'ª' };
const decode = s => String(s || '')
  .replace(/&#x([0-9a-f]+);/gi, (_, h) => String.fromCodePoint(parseInt(h, 16)))
  .replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(parseInt(d, 10)))
  .replace(/&([a-z]+);/gi, (m, n) => NOMEADAS[n] !== undefined ? NOMEADAS[n] : m);

const htmlParaTexto = h => decode(String(h || '')
  .replace(/<a [^>]*href="([^"]+)"[^>]*>/gi, ' $1 ')
  .replace(/<br\s*\/?>/gi, '\n').replace(/<\/p>/gi, '\n')
  .replace(/<[^>]+>/g, ' '))
  .replace(/[ \t]+/g, ' ');

const TIPOS = {
  'vacation': 'Férias',
  'termination': 'Rescisão',
  'payroll-registration': 'Admissão / Cadastro',
  'admission': 'Admissão / Cadastro',
  'leave': 'Afastamento',
  'absence': 'Afastamento',
  'removal': 'Afastamento',
  'payroll-entries': 'Lançamento de rubricas',
  'payroll-entry': 'Lançamento de rubricas',
  'general': 'Geral'
};
const SUBTIPOS = {
  'prior-notice': 'Aviso prévio de férias',
  'calculation': 'Cálculo',
  'employee': 'Cadastro de empregado'
};

const out = [];
for (const item of $input.all()) {
  const e = item.json;
  const htm = e.textHtml || e.html || '';
  let txt = e.textPlain || e.text || '';
  // O Onvio manda no texto puro só "Your email client does not support HTML messages".
  if (!txt.trim() || /does not support HTML/i.test(txt) || !/service-requesting/i.test(txt)) {
    txt = htm ? htmlParaTexto(htm) : decode(txt);
  }
  const plano = txt.replace(/\s+/g, ' ').trim();
  const todo = plano + ' ' + decode(htm);

  const linkM = todo.match(/https:\/\/onvio\.com\.br\/br-portal-do-cliente\/service-requesting\/([a-z0-9\-\/]+)\?id=([A-Za-z0-9]+)/i);
  if (!linkM) continue; // não é aviso de solicitação
  const caminho = linkM[1].toLowerCase().split('/').filter(Boolean);
  let tipo = TIPOS[caminho[0]] || ('Outros (' + caminho[0] + ')');
  const subtipo = SUBTIPOS[caminho[1]] || caminho[1] || '';

  let evento = 'outro';
  if (/foi cadastrad[ao]/i.test(plano)) evento = 'cadastrada';
  else if (/um tr[âa]mite/i.test(plano)) evento = 'tramite';
  else if (/foi conclu[íi]d[ao]/i.test(plano)) evento = 'concluida';

  let titulo = '';
  const m = plano.match(/tr[âa]mite (?:na|em uma) solicita[çc][ãa]o de (.+?) foi feito/i)
         || plano.match(/solicita[çc][ãa]o de (.+?) foi (?:cadastrad|conclu)/i);
  if (m) titulo = m[1].replace(/^(servi[çc]o|aviso pr[ée]vio de f[ée]rias|c[áa]lculo de f[ée]rias)\s+/i, '').trim();
  if (!titulo) titulo = subtipo || tipo;

  // Solicitação "Geral": deduz o tipo pelo título.
  if (tipo === 'Geral') {
    const t = norm(titulo);
    if (/RESCIS|DEMISS|DESLIG/.test(t)) tipo = 'Rescisão';
    else if (/FERIAS/.test(t)) tipo = 'Férias';
    else if (/13|DECIMO/.test(t)) tipo = '13º salário';
    else if (/ADMISS|CONTRATAC/.test(t)) tipo = 'Admissão / Cadastro';
    else if (/AFAST|ATESTADO|LICENCA/.test(t)) tipo = 'Afastamento';
    else if (/RUBRICA|LANCAMENTO|HORAS EXTRAS|COMISS/.test(t)) tipo = 'Lançamento de rubricas';
  }

  const cm = plano.match(/para (?:o cliente|a empresa) (.+?)\.\s*(?:Clique|$)/i);
  const recebido = e.date ? new Date(e.date) : new Date();

  out.push({ json: {
    onvio_id: linkM[2].toUpperCase(),
    evento,
    tipo,
    subtipo: subtipo.slice(0, 150),
    titulo: titulo.slice(0, 250),
    cliente_onvio: cm ? cm[1].trim().slice(0, 300) : '',
    recebido_em: (isNaN(recebido) ? new Date() : recebido).toISOString(),
    link: linkM[0].slice(0, 500),
    assunto: (e.subject || '').slice(0, 250),
    message_id: String(e.messageId || (e.headers && e.headers['message-id']) || e.id || '').slice(0, 250)
  }});
}
return out;
