// Nó Code "Interpretar e-mail do Onvio" do fluxo n8n "DP - Notificações do Onvio" (QqI1ukYVbsE3Um0S).
// Versão para o Logic DP (docs/integracao-onvio-n8n.md, "Troca para o endpoint").
// Só interpreta o e-mail; o casamento com a carteira, a idempotência e o upsert ficam na função
// registrar_evento_onvio(jsonb), chamada pelo endpoint POST /api/integracao/onvio/eventos, que o nó
// HTTP Request seguinte chama com o corpo {{ JSON.stringify($json) }} (um item por chamada).
// Não envia corpo do e-mail nem anexos (podem ter dados pessoais de empregados).

const stripHtml = h => String(h || '')
  .replace(/<a [^>]*href="([^"]+)"[^>]*>/gi, ' $1 ')
  .replace(/<br\s*\/?>/gi, '\n').replace(/<\/p>/gi, '\n')
  .replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ')
  .replace(/&amp;/g, '&').replace(/[ \t]+/g, ' ');

// Caminho do link → tipo. Afastamento e rubricas: NÃO confirmados (ajustar com o 1º e-mail real).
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
  const txt = e.textPlain || e.text || '';
  const htm = e.textHtml || e.html || '';
  const texto = txt.trim() ? txt : stripHtml(htm);
  const plano = texto.replace(/\s+/g, ' ');
  const todo = texto + ' ' + htm;

  const linkM = todo.match(/https:\/\/onvio\.com\.br\/br-portal-do-cliente\/service-requesting\/([a-z0-9\-\/]+)\?id=([A-Za-z0-9]+)/);
  if (!linkM) continue;                         // não é aviso de solicitação
  const caminho = linkM[1].split('/');
  const tipo = TIPOS[caminho[0]] || ('Outros (' + caminho[0] + ')');
  const subtipo = SUBTIPOS[caminho[1]] || caminho[1] || '';

  // Evento pela frase fixa do aviso ("... foi <cadastrada|feito|concluída> no Onvio Portal do Cliente"),
  // ancorada no fim: um título digitado pelo cliente com "foi cadastrada" não muda o evento.
  let evento = 'outro';
  const ev = plano.match(/foi (cadastrad[ao]|feito|conclu[íi]d[ao]) no Onvio Portal do Cliente/i);
  if (ev) {
    const v = ev[1].toLowerCase();
    evento = v.startsWith('cadastrad') ? 'cadastrada' : (v === 'feito' ? 'tramite' : 'concluida');
    if (evento === 'tramite' && !/um tr[âa]mite/i.test(plano)) evento = 'outro';
  }

  let titulo = '';
  const m = plano.match(/tr[âa]mite (?:na|em uma) solicita[çc][ãa]o de (.+) foi feito no Onvio Portal/i)
         || plano.match(/solicita[çc][ãa]o de (.+) foi (?:cadastrad|conclu)[^ ]* no Onvio Portal/i);
  if (m) titulo = m[1].replace(/^(servi[çc]o|aviso pr[ée]vio de f[ée]rias|c[áa]lculo de f[ée]rias)\s+/i, '').trim();
  if (!titulo) titulo = subtipo;

  const cm = plano.match(/para (?:o cliente|a empresa) (.+?)\.\s*(?:Clique|$)/i);
  const recebido = e.date ? new Date(e.date) : new Date();

  out.push({ json: {
    onvio_id: linkM[2].toUpperCase(),
    evento,
    tipo,
    subtipo,
    titulo: titulo.slice(0, 250),
    cliente_onvio: cm ? cm[1].trim() : '',
    recebido_em: (isNaN(recebido) ? new Date() : recebido).toISOString(),
    link: linkM[0],
    assunto: (e.subject || '').slice(0, 250),
    message_id: (e.metadata && (e.metadata['message-id'] || e.metadata.messageId)) || e.messageId || e.id || ''
  }});
}
return out;
