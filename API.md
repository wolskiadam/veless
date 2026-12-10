# API dla programów i agentów AI

Veless ma własne API do zarządzania zamówieniami i magazynem z zewnętrznych programów, na przykład
agenta Muse, Claude albo własnego skryptu. Są dwie drogi wejścia na tych samych kluczach i uprawnieniach:

| Droga | Adres | Dla kogo |
|---|---|---|
| **MCP** (Model Context Protocol, Streamable HTTP) | `https://twoj-adres/api/mcp` | agenci AI: Muse, Claude, inne |
| **REST** (JSON) | `https://twoj-adres/api/v1/...` | skrypty i integracje |
| Opis OpenAPI 3.1 | `https://twoj-adres/api/v1/openapi.json` | agenci, którzy sami budują połączenie z opisu |

`twoj-adres` to adres katalogu `public/` (ten sam co `APP_BASE_URL`). Gdy serwer nie obsługuje `.htaccess`,
działa też forma `.../api/index.php/v1/orders` i `.../api/index.php/mcp`.

## Włączenie

API jest **domyślnie wyłączone**. Administrator:

1. otwiera **System → Klucze API** i klika **Włącz API** (z hasłem do panelu),
2. tworzy klucz: nazwa, konto, w którego imieniu klucz działa, zakresy, data ważności, opcjonalnie lista adresów IP,
3. kopiuje klucz od razu, bo pokazujemy go tylko raz (w bazie jest tylko jego skrót SHA-256).

`API_FORCE_OFF=1` w `.env` wyłącza API twardo, niezależnie od panelu. W wersji demo API zawsze jest wyłączone.

## Zakresy

| Zakres | Co daje |
|---|---|
| `orders:read` | lista i szczegóły zamówień, pozycje, dostawa, przesyłki z numerami, statusy; **bez** danych osobowych |
| `customers:read` | dane klienta w zamówieniach: imię i nazwisko, e-mail, telefon, adresy, uwagi (RODO) |
| `orders:write` | zmiana statusu (jak w panelu: automatyzacje, e-maile, dokumenty, status do sklepu/Allegro) i planowanej daty nadania |
| `products:read` | produkty: SKU, nazwa, stan, stan faktyczny, minimalny stan, cena, EAN, kategorie |
| `products:write` | zmiana stanu (ustaw albo o różnicę) i ceny; nowy stan idzie do sklepów i ofert Allegro |

Zapis zawsze dodaje odczyt tego samego obszaru. Nadawaj tylko to, czego agent naprawdę potrzebuje.

## Bezpieczeństwo

- Klucz w nagłówku `Authorization: Bearer vls_…` (albo `X-Api-Key`). Klucza w adresie URL nie przyjmujemy.
- Klucz należy do konta panelu: wyłączone konto = klucz nie działa. Do tego data ważności, odwołanie jednym
  kliknięciem i opcjonalna lista adresów IP lub sieci (CIDR).
- Limity: 120 zapytań na minutę na klucz, z tego najwyżej 30 zmian. 20 nieudanych prób z jednego adresu IP
  blokuje go na 15 minut.
- Dziennik każdego wywołania (System → Klucze API, trzymany 90 dni): klucz, ścieżka lub narzędzie MCP, wynik, adres IP,
  czas i krótki opis zmiany. Bez treści żądań, kluczy i danych klientów.
- Zmiany zamówień widać w historii zamówienia jako „API: <nazwa klucza>”.
- Strona Klucze API jest tylko dla administratora (jak Użytkownicy).

## Podłączenie agenta Muse

1. Utwórz klucz „Muse” z potrzebnymi zakresami i datą ważności.
2. Poproś Muse o połączenie z serwerem MCP `https://twoj-adres/api/mcp` (Streamable HTTP, nagłówek `Authorization: Bearer`).
3. Gdy Muse poprosi o klucz, wklej go w jego oknie na dane logowania, nie w zwykłej wiadomości.

Muse działa w chmurze, więc instalacja musi być dostępna z internetu (na komputerze w trybie Docker nie zadziała).

## Narzędzia MCP

Agent widzi tylko narzędzia z zakresów swojego klucza (wywołanie ukrytego narzędzia i tak jest odrzucane).

| Narzędzie | Zakres |
|---|---|
| `get_account_info` | każdy klucz |
| `list_order_statuses`, `list_orders`, `get_order` | `orders:read` |
| `set_order_status`, `set_planned_ship_date` | `orders:write` |
| `list_products`, `get_product` | `products:read` |
| `update_product` | `products:write` |

## REST - przykłady

```bash
KEY=vls_...
BASE=https://twoj-adres/api

curl -H "Authorization: Bearer $KEY" "$BASE/v1/orders?status=processing&limit=10"
curl -H "Authorization: Bearer $KEY" "$BASE/v1/orders/45964"
curl -X POST -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
     -d '{"status":"shipped"}' "$BASE/v1/orders/45964/status"
curl -H "Authorization: Bearer $KEY" "$BASE/v1/products?low_stock=1"
curl -X PATCH -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
     -d '{"stock_delta":-2}' "$BASE/v1/products/12"
```

| Metoda i ścieżka | Zakres |
|---|---|
| `GET /v1/me` | każdy klucz |
| `GET /v1/statuses` | `orders:read` |
| `GET /v1/orders` (`status`, `lifecycle`, `created_from`, `created_to`, `updated_since`, `search`, `limit`, `page`) | `orders:read` |
| `GET /v1/orders/{id}` | `orders:read` (+ `customers:read` = dane klienta) |
| `POST /v1/orders/{id}/status` `{"status": "..."}` | `orders:write` |
| `PUT /v1/orders/{id}/planned-ship-date` `{"date": "RRRR-MM-DD" \| null}` | `orders:write` |
| `GET /v1/products` (`search`, `sku`, `low_stock`, `limit`, `page`) | `products:read` |
| `GET /v1/products/{id}` | `products:read` |
| `PATCH /v1/products/{id}` `{"stock"}` albo `{"stock_delta"}`, opcjonalnie `{"price"}` | `products:write` |

Błędy mają postać `{"error": "kod", "message": "opis"}`: 401 (klucz), 403 (`insufficient_scope`), 404, 422 (dane),
429 (limit, nagłówek `Retry-After`).

Ten sam opis jest w panelu: **System → Baza wiedzy → API dla agentów AI** (`help.php?a=api`).

Kod: `src/Api/` (klucze, operacje, MCP, OpenAPI), wejście `public/api/index.php`, strona `public/admin/api_keys.php`,
testy `tests/api_http.php`.
