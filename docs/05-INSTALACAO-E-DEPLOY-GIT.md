# 05 — Instalação, Ambiente e Publicação Profissional no Git

## 1. Requisitos de Ambiente

- **PHP**: 8.0 ou superior com extensões `pdo_mysql`, `fileinfo`, `mbstring`, `json` e `session`.
- **MySQL / MariaDB**: 5.7+ / MariaDB 10.4+ (InnoDB + `utf8mb4`).
- **Servidor Web**: Apache 2.4+ (XAMPP / Linux) com `AllowOverride All` habilitado para `uploads/.htaccess`, ou Nginx com regra equivalente bloqueando execução PHP dentro de `/uploads/`.
- **Opcional (apenas para recompilar `src/ts/`)**: Node.js 18+ (`npm run typecheck` e `npm run build`). O bundle compilado `assets/js/sgti-core.js` já acompanha o repositório.

---

## 2. Instalação Local (XAMPP — Windows)

1. Inicie **Apache** e **MySQL** no painel do XAMPP.
2. Crie o banco e importe o schema completo:
   ```powershell
   & 'C:\xampp\mysql\bin\mysql.exe' -u root -e "CREATE DATABASE IF NOT EXISTS sistema_manutencao CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   Get-Content 'C:\xampp\htdocs\manutenção\database\sistema_manutencao.sql' -Raw | & 'C:\xampp\mysql\bin\mysql.exe' -u root sistema_manutencao
   ```
3. Acesse `http://localhost/manuten%C3%A7%C3%A3o/login.php`.
4. (Opcional) Para usar credenciais personalizadas de banco, defina as variáveis `SGTI_DB_HOST`, `SGTI_DB_NAME`, `SGTI_DB_USER` e `SGTI_DB_PASS` conforme [`.env.example`](../.env.example).

---

## 3. Como Publicar e Manter o Projeto no GitHub / GitLab

### Passo 1 — Instalar o Git (caso ainda não esteja instalado no Windows)
```powershell
winget install --id Git.Git -e --source winget
```
> Após instalar, abra um novo terminal PowerShell para reconhecer o comando `git`.

### Passo 2 — Configurar sua identidade profissional
```powershell
git config --global user.name "Seu Nome Completo"
git config --global user.email "seu.email@empresa.com"
git config --global init.defaultBranch main
```

### Passo 3 — Inicializar o repositório e criar o commit inicial organizado
```powershell
cd 'C:\xampp\htdocs\manutenção'
git init
git status
git add .
git commit -m "feat: release inicial SGTI Tech Level v3.1 (Multi-Tenant, Chat Privado, Configuracoes e Docs)"
```

> **Segurança verificada**: o arquivo [`.gitignore`](../.gitignore) impede automaticamente o envio de arquivos `.env`, logs e uploads privados de usuários (`uploads/chat/t*/` e `uploads/avatars/t*/`), mantendo a estrutura protegida (`uploads/.htaccess` e `index.html`).

### Passo 4 — Conectar ao repositório remoto (GitHub / GitLab) e enviar
Crie um repositório vazio no seu GitHub/GitLab (sem README/gitignore, pois já estão prontos) e execute:
```powershell
git remote add origin https://github.com/SEU_USUARIO/SEU_REPOSITORIO.git
git push -u origin main
```

### Passo 5 — Fluxo diário recomendado
```powershell
git checkout -b feat/nome-da-melhoria
# ... faça suas alterações e teste com php -l ...
git add .
git commit -m "feat(modulo): descricao clara da melhoria"
git push -u origin feat/nome-da-melhoria
```
