"""Gera locales/pt_BR.po, locales/en_GB.po e os .mo correspondentes a partir de locales/tonerqr.pot.

Uso (na raiz do plugin): python tools/extract_strings.py && python tools/build_locales.py
Os msgids estão em português do Brasil, então pt_BR repete o msgid; en_GB vem do dicionário abaixo.
Strings sem tradução em inglês caem no msgid (português) e são listadas no aviso final.
"""
import re
import struct

EN = {
    "Validade do QR (minutos)": "QR validity (minutes)",
    "Validade da reserva (horas)": "Reservation validity (hours)",
    "%1$s deve ser um número inteiro entre %2$d e %3$d.": "%1$s must be a whole number between %2$d and %3$d.",
    "Expira as reservas de toner vencidas e devolve a unidade ao saldo": "Expires overdue toner reservations and returns the unit to the available balance",
    "%d reserva(s) expirada(s)": "%d reservation(s) expired",
    "Expira as reservas de toner vencidas": "Expires overdue toner reservations",
    "Requisitar toner (criar, ver e cancelar as próprias requisições)": "Request toner (create, view and cancel own requests)",
    "Entregar toner (ler QR, confirmar entrega e ver todas as requisições)": "Deliver toner (scan QR, confirm delivery and view all requests)",
    "Gerenciar (relatórios, configuração e cancelar qualquer requisição)": "Manage (reports, settings and cancel any request)",
    "Retirada de toner": "Toner withdrawal",
    "Impressora": "Printer",
    "Setor (entidade)": "Department (entity)",
    "Setor (local)": "Department (location)",
    "Centro de custo": "Cost center",
    "Toner": "Toner",
    "Detalhado (uma linha por entrega)": "Detailed (one row per delivery)",
    "removido": "removed",
    "removida": "removed",
    "sem setor": "no department",
    "sem local": "no location",
    "sem centro de custo": "no cost center",
    "Entregue em": "Delivered at",
    "Solicitante": "Requester",
    "Entregue por": "Delivered by",
    "Quantidade entregue": "Quantity delivered",
    "Total": "Total",
    "Relatório de consumo de toner": "Toner consumption report",
    "Entrega de toner": "Toner delivery",
    "Reserva válida até": "Reservation valid until",
    "Aguardando retirada": "Awaiting pickup",
    "Entregue": "Delivered",
    "Cancelada": "Cancelled",
    "Expirada": "Expired",
    "Impressora inválida.": "Invalid printer.",
    "Você não tem acesso a esta impressora.": "You do not have access to this printer.",
    "Este toner não é compatível com a impressora escolhida.": "This toner is not compatible with the selected printer.",
    "O sistema está ocupado. Tente novamente em instantes.": "The system is busy. Please try again in a moment.",
    "Você já tem uma requisição pendente para esta impressora e este toner.": "You already have a pending request for this printer and toner.",
    "Não há saldo disponível deste toner.": "There is no available balance of this toner.",
    "Não foi possível gravar a requisição.": "The request could not be saved.",
    "Requisição não encontrada.": "Request not found.",
    "Só é possível gerar novo QR para requisição pendente.": "A new QR can only be generated for a pending request.",
    "A reserva venceu. Faça uma nova requisição.": "The reservation has expired. Please make a new request.",
    "Só é possível cancelar requisição pendente.": "Only a pending request can be cancelled.",
    "Configuração salva.": "Settings saved.",
    "Configuração da retirada de toner": "Toner withdrawal settings",
    "Quantidade máxima por requisição": "Maximum quantity per request",
    "Fixa em 1 nesta versão.": "Fixed at 1 in this version.",
    "QR válido. Confira os dados e confirme a entrega.": "Valid QR. Check the details and confirm the delivery.",
    "Assinatura inválida: o QR foi adulterado, está incompleto ou foi substituído por um mais novo. Não entregue.": "Invalid signature: the QR was tampered with, is incomplete or was replaced by a newer one. Do not deliver.",
    "QR expirado. Peça ao solicitante para gerar um novo QR na requisição.": "QR expired. Ask the requester to generate a new QR on the request.",
    "Esta requisição já foi entregue. Nenhuma nova baixa de estoque foi feita.": "This request has already been delivered. No further stock was deducted.",
    "Requisição cancelada pelo solicitante. Não entregue.": "Request cancelled by the requester. Do not deliver.",
    "A reserva venceu. O solicitante precisa fazer uma nova requisição.": "The reservation has expired. The requester must make a new request.",
    "Você não tem permissão para confirmar entregas desta requisição.": "You are not allowed to confirm deliveries for this request.",
    "O solicitante não pode confirmar a própria requisição. Outro almoxarife deve fazê-lo.": "The requester cannot confirm their own request. Another storekeeper must do it.",
    "Não há saldo físico deste toner no estoque. A entrega não pode ser confirmada.": "There is no physical stock of this toner. The delivery cannot be confirmed.",
    "Muitas leituras inválidas seguidas. Aguarde alguns minutos antes de tentar de novo.": "Too many invalid scans in a row. Wait a few minutes before trying again.",
    "Não foi possível concluir a entrega. Nada foi alterado; tente novamente.": "The delivery could not be completed. Nothing was changed; please try again.",
    "Entrega confirmada e estoque baixado.": "Delivery confirmed and stock deducted.",
    "Entrega não confirmada.": "Delivery not confirmed.",
    "Direitos atualizados.": "Rights updated.",
    "Entregue a partir de": "Delivered from",
    "Entregue até": "Delivered until",
    "Agrupar por": "Group by",
    "Filtrar": "Filter",
    "Total de entregas no período: %d": "Total deliveries in the period: %d",
    "Exportar CSV": "Export CSV",
    "Nenhuma entrega no período.": "No deliveries in the period.",
    "Requisição criada. Apresente o QR no almoxarifado.": "Request created. Show the QR at the storeroom.",
    "Requisição cancelada.": "Request cancelled.",
    "A câmera só funciona em página segura (HTTPS). Use o leitor USB ou o campo abaixo.": "The camera only works on a secure page (HTTPS). Use the USB reader or the field below.",
    "Permissão da câmera negada. Libere o acesso à câmera nas configurações do navegador.": "Camera permission denied. Allow camera access in the browser settings.",
    "Não foi possível acessar a câmera deste aparelho.": "Could not access this device's camera.",
    "Aponte a câmera para o QR da requisição.": "Point the camera at the request QR.",
    "QR lido. Abrindo a requisição…": "QR read. Opening the request…",
    "Este QR não é de uma requisição de toner. Continue apontando.": "This QR is not a toner request. Keep pointing.",
    "Ler QR com a câmera": "Scan QR with the camera",
    "Abrir câmera": "Open camera",
    "Fechar câmera": "Close camera",
    "Ou digite/cole o código do QR (leitor USB)": "Or type/paste the QR code (USB reader)",
    "Leia o QR com o leitor ou cole o link": "Scan the QR with the reader or paste the link",
    "O leitor USB digita o conteúdo do QR e pressiona Enter. Também é possível abrir o QR com a câmera do celular.": "The USB reader types the QR content and presses Enter. You can also open the QR with the phone camera.",
    "Consultar": "Look up",
    "Requisição de toner": "Toner request",
    "Setor": "Department",
    "Estoque físico": "Physical stock",
    "Controle do toner": "Toner control",
    "Texto do QR": "QR text",
    "Copiar texto do QR": "Copy QR text",
    "Copiado!": "Copied!",
    "Recebi o toner vazio do mesmo modelo (troca obrigatória)": "I received the empty toner of the same model (mandatory exchange)",
    "Confirme o recebimento do toner vazio do mesmo modelo para concluir a troca.": "Confirm receipt of the empty toner of the same model to complete the exchange.",
    "reservado:": "reserved:",
    "limite para alerta:": "alarm threshold:",
    "estoque alvo:": "target stock:",
    "Confirmar entrega": "Confirm delivery",
    "Ler outro QR": "Scan another QR",
    "Nova requisição de toner": "New toner request",
    "Escolha primeiro a impressora": "Choose the printer first",
    "Observação": "Note",
    "Requisitar": "Request",
    "Voltar": "Back",
    "Escolha o toner": "Choose the toner",
    "Nenhum toner compatível com saldo disponível para esta impressora.": "No compatible toner with an available balance for this printer.",
    "Validade do QR:": "QR validity:",
    "Mostre este QR ao almoxarife. Cada QR vale para uma única entrega.": "Show this QR to the storekeeper. Each QR is valid for a single delivery.",
    "Não há QR válido no momento. Gere um novo; a reserva continua valendo.": "There is no valid QR right now. Generate a new one; the reservation is still valid.",
    "Gerar novo QR": "Generate new QR",
    "Cancelar esta requisição?": "Cancel this request?",
    "Cancelar requisição": "Cancel request",
}


def po_escape(s):
    return s.replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n')


def po_unescape(s):
    return s.replace('\\n', '\n').replace('\\"', '"').replace('\\\\', '\\')


def read_msgids(pot):
    ids = []
    for m in re.finditer(r'^msgid "(.*)"$', open(pot, encoding='utf-8').read(), re.M):
        s = po_unescape(m.group(1))
        if s:
            ids.append(s)
    return ids


def write_po(path, lang, pairs):
    out = ['# Tradução do plugin tonerqr (%s)' % lang, 'msgid ""', 'msgstr ""',
           '"Project-Id-Version: tonerqr\\n"', '"Language: %s\\n"' % lang,
           '"Content-Type: text/plain; charset=UTF-8\\n"', '"Content-Transfer-Encoding: 8bit\\n"', '']
    for k, v in pairs:
        out += ['msgid "%s"' % po_escape(k), 'msgstr "%s"' % po_escape(v), '']
    open(path, 'w', encoding='utf-8', newline='\n').write('\n'.join(out))


def write_mo(path, pairs):
    """Gera um .mo (formato GNU) sem depender do msgfmt."""
    entries = [('', 'Content-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n')] + sorted(pairs)
    ids = b''
    strs = b''
    offsets = []
    for k, v in entries:
        kb, vb = k.encode('utf-8'), v.encode('utf-8')
        offsets.append((len(ids), len(kb), len(strs), len(vb)))
        ids += kb + b'\0'
        strs += vb + b'\0'
    n = len(entries)
    keystart = 7 * 4 + 16 * n
    valuestart = keystart + len(ids)
    koffsets, voffsets = [], []
    for o1, l1, o2, l2 in offsets:
        koffsets += [l1, o1 + keystart]
        voffsets += [l2, o2 + valuestart]
    data = struct.pack('Iiiiiii', 0x950412DE, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    data += struct.pack('%di' % len(koffsets), *koffsets) + struct.pack('%di' % len(voffsets), *voffsets)
    open(path, 'wb').write(data + ids + strs)


def main():
    ids = read_msgids('locales/tonerqr.pot')
    missing = [i for i in ids if i not in EN]
    unused = [k for k in EN if k not in ids]
    write_po('locales/pt_BR.po', 'pt_BR', [(i, i) for i in ids])
    write_po('locales/en_GB.po', 'en_GB', [(i, EN.get(i, i)) for i in ids])
    write_mo('locales/pt_BR.mo', [(i, i) for i in ids])
    write_mo('locales/en_GB.mo', [(i, EN.get(i, i)) for i in ids])
    print(len(ids), 'strings;', 'sem tradução em inglês:', missing, '; dicionário sem uso:', unused)


if __name__ == '__main__':
    main()
