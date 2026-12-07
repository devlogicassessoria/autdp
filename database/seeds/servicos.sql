-- Catálogo de serviços e etapas (ver docs/regras-negocio.md §1, §2 e §4)
-- regra_prazo: {"tipo":"dia_fixo","dia":N,"mes":"competencia|seguinte"} | {"tipo":"dia_util","n":N,"mes":"seguinte"}
--              | {"tipo":"data_anual","dia":D,"mes":M,"ano":"competencia|seguinte"} | {"por_tipo_folha":{...}}
-- Ajuste: data em dia não útil → próximo dia útil (exceto regras "dia_util", já úteis).

INSERT INTO servicos (codigo, nome, nome_curto, mes_competencia, regra_prazo, ordem, tipos_aplicaveis, grupo) VALUES
('folha','Fechamento da folha','Folha',NULL,
 '{"por_tipo_folha":{"domestica":{"tipo":"dia_util","n":2,"mes":"seguinte"},"variavel":{"tipo":"dia_util","n":3,"mes":"seguinte"},"fixa":{"tipo":"dia_fixo","dia":30,"mes":"competencia"},"prolabore":{"tipo":"dia_fixo","dia":30,"mes":"competencia"}}}',
 1,'{variavel,fixa,domestica,prolabore}','Folha'),
('fgts','Entrega do FGTS salário','FGTS',NULL,'{"tipo":"dia_fixo","dia":14,"mes":"seguinte"}',2,'{variavel,fixa,domestica}','Guias'),
('inss','Entrega do INSS salário','INSS',NULL,'{"tipo":"dia_fixo","dia":14,"mes":"seguinte"}',3,'{variavel,fixa,domestica,prolabore}','Guias'),
('dctf','Entrega da DCTFWeb','DCTFWeb',NULL,'{"tipo":"dia_fixo","dia":20,"mes":"seguinte"}',4,'{variavel,fixa,prolabore}','Guias'),
('d13a','Fechamento do 13º – 1ª parcela','13º 1ª',11,'{"tipo":"data_anual","dia":25,"mes":11,"ano":"competencia"}',5,'{variavel,fixa,domestica}','13º salário'),
('f13a','Entrega do FGTS do 13º – 1ª parcela','FGTS 13º 1ª',11,'{"tipo":"data_anual","dia":14,"mes":12,"ano":"competencia"}',6,'{variavel,fixa,domestica}','13º salário'),
('d13b','Fechamento do 13º – 2ª parcela','13º 2ª',12,'{"tipo":"data_anual","dia":14,"mes":12,"ano":"competencia"}',7,'{variavel,fixa,domestica}','13º salário'),
('i13b','Entrega do INSS do 13º – 2ª parcela','INSS 13º 2ª',12,'{"tipo":"data_anual","dia":14,"mes":1,"ano":"seguinte"}',8,'{variavel,fixa,domestica}','13º salário'),
('f13b','Entrega do FGTS do 13º – 2ª parcela','FGTS 13º 2ª',12,'{"tipo":"data_anual","dia":14,"mes":1,"ano":"seguinte"}',9,'{variavel,fixa,domestica}','13º salário');

INSERT INTO servico_etapas (servico_codigo, tipo_folha, ordem, descricao, indica_entrega) VALUES
-- folha (geral)
('folha',NULL,1,'Informações recebidas',false),
('folha',NULL,2,'Lançado/importado na Domínio',false),
('folha',NULL,3,'Cálculo conferido',false),
('folha',NULL,4,'Enviada para validação',false),
('folha',NULL,5,'Validada pelo cliente',false),
('folha',NULL,6,'Relatórios salvos',false),
('folha',NULL,7,'eSocial transmitido (S-1200/1210/1299)',false),
('folha',NULL,8,'Enviada ao cliente',true),
-- folha doméstica
('folha','domestica',1,'Informações recebidas',false),
('folha','domestica',2,'Folha lançada no eSocial Doméstico',false),
('folha','domestica',3,'Cálculo conferido',false),
('folha','domestica',4,'Enviada para validação',false),
('folha','domestica',5,'Validada pelo cliente',false),
('folha','domestica',6,'Recibos salvos na pasta',false),
('folha','domestica',7,'Folha encerrada no eSocial',false),
('folha','domestica',8,'Enviada ao cliente',true),
-- guias
('fgts',NULL,1,'Guia emitida (FGTS Digital)',false),
('fgts',NULL,2,'Salva na pasta',false),
('fgts',NULL,3,'Enviada ao cliente',true),
('fgts','domestica',1,'DAE emitido (eSocial Doméstico)',false),
('fgts','domestica',2,'Salvo na pasta',false),
('fgts','domestica',3,'Enviado ao cliente',true),
('inss',NULL,1,'DARF emitido (DCTFWeb)',false),
('inss',NULL,2,'Salvo na pasta',false),
('inss',NULL,3,'Enviado ao cliente',true),
('inss','domestica',1,'DAE emitido (eSocial Doméstico)',false),
('inss','domestica',2,'Salvo na pasta',false),
('inss','domestica',3,'Enviado ao cliente',true),
('dctf',NULL,1,'Valores conferidos',false),
('dctf',NULL,2,'Transmitida',true),
-- 13º
('d13a',NULL,1,'Cálculo conferido',false),
('d13a',NULL,2,'Recibos e extrato salvos',false),
('d13a',NULL,3,'Enviado ao cliente',true),
('f13a',NULL,1,'Guia emitida',false),
('f13a',NULL,2,'Enviada ao cliente',true),
('d13b',NULL,1,'Cálculo conferido',false),
('d13b',NULL,2,'Recibos e extrato salvos',false),
('d13b',NULL,3,'eSocial 13º transmitido',false),
('d13b',NULL,4,'Enviado ao cliente',true),
('i13b',NULL,1,'DARF emitido',false),
('i13b',NULL,2,'Enviado ao cliente',true),
('f13b',NULL,1,'Guia emitida',false),
('f13b',NULL,2,'Enviada ao cliente',true);
