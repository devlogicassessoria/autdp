# Exemplos de avisos do Onvio (recebidos em 21/11/2026)

Use como base para fixtures de teste, trocando nomes de pessoas e empresas por dados fictícios.

## Nova solicitação (férias)
> Gostaríamos de informá-lo que a solicitação de aviso prévio de férias SOLICITAÇÃO DE TESTE!! TESTANDO NOTIFICAÇÃO DO SISTEMA foi cadastrada no Onvio Portal do Cliente para o cliente LOGIC ASSESSORIA EMPRESARIAL LTDA.
> Clique [aqui](https://onvio.com.br/br-portal-do-cliente/service-requesting/vacation/prior-notice?id=7B4B073A38514C699F4DFDC30D13848C) para ir ao Onvio Portal do Cliente…

Esperado: evento `cadastrada`, tipo Férias / Aviso prévio de férias, cliente LOGIC ASSESSORIA EMPRESARIAL (código 12), status "Aguardando escritório".

## Trâmite (férias)
> Gostaríamos de informá-lo que um trâmite na solicitação de serviço SOLICITAÇÃO DE TESTE!! TESTANDO NOTIFICAÇÃO DO SISTEMA foi feito no Onvio Portal do Cliente para o cliente LOGIC ASSESSORIA EMPRESARIAL LTDA.

Esperado: evento `tramite`, mesmo `onvio_id`, status "Nova movimentação", `aberta_em` preservado.

## Concluída (rescisão)
> Gostaríamos de informá-lo que a solicitação de serviço Aviso Indenizado de [Funcionário] foi concluída no Onvio Portal do Cliente para a empresa SCALAR TELECOMUNICACOES PE LTDA.
> …/service-requesting/termination/calculation?id=F037F50A008B4060967573E67ED762BA

Esperado: evento `concluida`, tipo Rescisão / Cálculo, cliente 888 (sem acento no e-mail, com acento no cadastro), responsável = responsável de rescisões.

## Trâmite (cadastro de empregado) — cliente ambíguo
> Gostaríamos de informá-lo que um trâmite em uma solicitação de cadastro de empregado foi feito no Onvio Portal do Cliente para o cliente KING ALFA LTDA.
> …/service-requesting/payroll-registration/employee?id=017923309ABD41CE8F2DC51EB5131614

Esperado: tipo Admissão / Cadastro, título "cadastro de empregado", `cod_cliente = 1086|1088|1087`, `cliente_ok = false`.

## E-mail que não é aviso
Qualquer e-mail sem link `service-requesting` → ignorado.
