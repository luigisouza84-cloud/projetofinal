document.addEventListener("DOMContentLoaded", () => {
    // 1. Validação client-side de quantidades e preços
    document.querySelectorAll("form").forEach((form) => {
        form.addEventListener("submit", (e) => {
            const qtdInputs = form.querySelectorAll('input[type="number"][min="1"]');
            for (const input of qtdInputs) {
                const val = Number(input.value);
                if (!Number.isFinite(val) || val < 1) {
                    e.preventDefault();
                    alert("Informe uma quantidade maior ou igual a 1.");
                    input.focus();
                    return;
                }
            }

            const precoInputs = form.querySelectorAll('input[name="preco"], input[name="novo_preco"]');
            for (const input of precoInputs) {
                const val = Number(input.value);
                if (!Number.isFinite(val) || val < 0) {
                    e.preventDefault();
                    alert("O preço não pode ser negativo.");
                    input.focus();
                    return;
                }
            }
        });
    });

    // 2. AJAX ao selecionar produto em movimentações
    const selectProdutoVenda = document.getElementById("produto_venda");
    if (selectProdutoVenda) {
        let infoBox = document.getElementById("ajax-produto-info");
        if (!infoBox) {
            infoBox = document.createElement("p");
            infoBox.id = "ajax-produto-info";
            infoBox.style.marginTop = "8px";
            selectProdutoVenda.closest("form")?.insertAdjacentElement("afterend", infoBox);
        }

        selectProdutoVenda.addEventListener("change", async () => {
            const id = Number(selectProdutoVenda.value);
            if (!id) {
                infoBox.textContent = "";
                return;
            }
            infoBox.textContent = "Consultando estoque...";
            try {
                const resp = await fetch(`../api/produto_info.php?id=${encodeURIComponent(id)}`);
                const data = await resp.json();
                if (!resp.ok || !data.ok) {
                    infoBox.textContent = data.erro || "Erro ao consultar produto.";
                    return;
                }
                const p = data.produto;
                infoBox.innerHTML =
                    `<strong>${escapeHtml(p.produto)}</strong> (${escapeHtml(p.categoria)}) — ` +
                    `Preço: <strong>R$ ${Number(p.preco).toFixed(2).replace(".", ",")}</strong> | ` +
                    `Disponível: <strong>${Number(p.quantidade_estoque)}</strong> | ` +
                    `Status: <strong>${escapeHtml(p.status_estoque)}</strong>`;
            } catch {
                infoBox.textContent = "Falha na requisição AJAX.";
            }
        });
    }

    // 3. AJAX no Chat de IA apontando para ../api/chat.php
    const formChat = document.getElementById("form-chat-ia");
    const inputMsg = document.getElementById("mensagem-ia");
    const historico = document.getElementById("chat-historico");
    const btnEnviar = document.getElementById("btn-enviar-ia");

    if (formChat && inputMsg && historico) {
        formChat.addEventListener("submit", async (e) => {
            e.preventDefault();
            const texto = inputMsg.value.trim();
            if (!texto) {
                alert("Digite uma mensagem.");
                inputMsg.focus();
                return;
            }

            const pUser = document.createElement("p");
            pUser.innerHTML = `<strong>Você:</strong> ${escapeHtml(texto)}`;
            historico.appendChild(pUser);

            const pBot = document.createElement("p");
            pBot.innerHTML = `<strong>Assistente:</strong> <em>Pensando...</em>`;
            historico.appendChild(pBot);
            historico.scrollTop = historico.scrollHeight;

            inputMsg.value = "";
            if (btnEnviar) btnEnviar.disabled = true;

            try {
                const resp = await fetch("../api/chat.php", {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({ mensagem: texto }),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) {
                    pBot.innerHTML = `<strong>Assistente (Erro):</strong> ${escapeHtml(data.erro || "Erro desconhecido")}`;
                } else {
                    pBot.innerHTML = `<strong>Assistente:</strong> ${escapeHtml(data.resposta).replace(/\n/g, "<br>")}`;
                }
            } catch {
                pBot.innerHTML = `<strong>Assistente (Erro):</strong> Falha de conexão com o servidor.`;
            } finally {
                if (btnEnviar) btnEnviar.disabled = false;
                historico.scrollTop = historico.scrollHeight;
            }
        });
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;");
    }
});