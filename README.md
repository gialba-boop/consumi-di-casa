# Consumi di casa

Sito web (PHP + MySQL) che raccoglie consumi, clima e comandi di casa: bridge Raspberry Pi, Shelly, Shelly Cloud e dispositivi Casa.
Si installa su un normale spazio web con una pagina di installazione: niente da configurare a mano.

## Scarica

**[⬇ Scarica consumi-di-casa.zip](https://github.com/oremic/consumi-di-casa/releases/latest/download/consumi-di-casa.zip)** (ultima versione)

## Cosa serve

- Uno spazio web con **PHP 7.4 o più recente** ed estensione **PDO MySQL** (quasi tutti gli hosting le hanno).
- Un **database MySQL** (o MariaDB) vuoto.
- Meglio se il sito è in **https**.

## Installazione

1. **Crea il database.** Nel pannello del tuo hosting crea un database MySQL. Segnati quattro cose:
   server (spesso `localhost`), nome del database, utente e password.
2. **Scompatta lo zip** sul computer: dentro c'è la cartella `consumi`.
3. **Copia la cartella `consumi`** nello spazio web, di solito nella cartella principale del sito
   (con FileZilla o con il file manager dell'hosting).
4. **Apri la pagina di installazione** nel browser:
   `https://tuo-dominio/consumi/installa/`
   In alto vedi tre controlli: devono avere tutti ✓. Se uno ha ✗, sistemalo nel pannello dell'hosting e ricarica la pagina.
5. **Compila e premi «Installa»:**
   - *Database*: server, nome, utente e password del punto 1 (se l'hosting dà il server con la porta, scrivi `server:porta`);
   - *Account amministratore*: il nome utente e la password (almeno 10 caratteri) con cui entrerai nel sito.
6. **Fatto.** La pagina dice «Installazione completata» e la cartella `installa` si cancella da sola.
   Premi «Apri il sito» ed entra con l'account appena creato.

Fai l'installazione subito dopo aver copiato i file: finché non è fatta, la pagina di installazione è aperta a chiunque.

### Se qualcosa non va

| Cosa vedi | Cosa fare |
|---|---|
| «Non riesco a collegarmi al database» | Ricontrolla server, nome, utente e password nel pannello dell'hosting. |
| «Non riesco a cancellare la cartella installa» | Cancella a mano la cartella `consumi/installa` dallo spazio web. Finché c'è, il sito resta chiuso. |
| Il sito dice «Cancella la cartella installa…» | Come sopra. |
| Aprendo `/consumi/` torni sempre all'installazione | L'installazione non è finita: riaprila e completala. |

## Trasloco da un altro sito Consumi

Se copi nel nuovo database i dati del sito vecchio (export e import da phpMyAdmin) **prima** di aprire `installa/`,
l'installazione li tiene: non crea un account nuovo e si entra con l'account di prima.

## Dopo l'installazione

Le fonti si collegano dopo, mettendo il nuovo indirizzo `https://tuo-dominio/consumi/`:

- **bridge Raspberry Pi, Shelly e dispositivi Casa**: dalle loro pagine, dove si imposta il sito Consumi;
- **Shelly Cloud**: nel sito, voce «Shelly Cloud»;
- **case, stanze, dispositivi e altri account**: nel sito, voci «Case e dispositivi» e «Account».

## Cosa crea l'installazione

- le tabelle `casa_*` nel database;
- il file `consumi/config.php` con i dati del database (dal web non si legge);
- la cartella `consumi/backup-dati`, chiusa al pubblico, per i backup del bridge.

Per reinstallare da capo: cancella `consumi/config.php` e le tabelle `casa_*`, poi ricopia la cartella `installa`.
