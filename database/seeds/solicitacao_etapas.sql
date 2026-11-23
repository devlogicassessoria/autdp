-- Checklists das solicitações por demanda (docs/regras-negocio.md §5).
-- indica_entrega = etapa de entrega ao cliente (concluir sem ela: só gerente, com segunda confirmação).
-- Afastamento, rubricas e outra: checklist mínimo aprovado em 23/11/2026 como proposta a validar pela coordenação.

INSERT INTO dp.solicitacao_modelo_etapas (tipo, ordem, descricao, indica_entrega) VALUES
('admissao',1,'Documentos salvos na pasta',false),
('admissao',2,'Cadastro na Domínio',false),
('admissao',3,'Relatórios admissionais gerados',false),
('admissao',4,'Enviado ao cliente',true),
('ferias',1,'Cálculo na Domínio',false),
('ferias',2,'Recibo conferido',false),
('ferias',3,'Enviado ao cliente',true),
('ferias',4,'Recibo salvo na pasta',false),
('rescisao',1,'Extrato FGTS p/ fins rescisórios solicitado',false),
('rescisao',2,'Extrato recebido (24h)',false),
('rescisao',3,'Cálculo/TRCT conferido',false),
('rescisao',4,'Enviado para validação',false),
('rescisao',5,'Validado pelo cliente',false),
('rescisao',6,'eSocial enviado',false),
('rescisao',7,'Guia rescisória FGTS (se aplicável)',false),
('rescisao',8,'Seguro-desemprego (se aplicável)',false),
('rescisao',9,'Documentos enviados ao cliente',true),
('decimo_terceiro',1,'Cálculo conferido',false),
('decimo_terceiro',2,'Recibos e extrato salvos',false),
('decimo_terceiro',3,'Enviado ao cliente',true),
('afastamento',1,'Lançado na Domínio',false),
('afastamento',2,'eSocial enviado (S-2230)',false),
('afastamento',3,'Enviado ao cliente',true),
('rubricas',1,'Lançadas na Domínio',false),
('rubricas',2,'Conferidas',false),
('rubricas',3,'Enviado ao cliente',true),
('outra',1,'Enviado ao cliente',true);
