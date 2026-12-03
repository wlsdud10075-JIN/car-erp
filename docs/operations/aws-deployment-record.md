# car-erp AWS Lightsail 배포 기록 (운영)

> 최초 작성: 2026-05-26 / 최종 갱신: 2026-11-11 (2) (바이어 승계 안내)
> 대상: car-erp ERP 운영 배포 — **heysellcar 회사용** 인스턴스. 사용자 ~20명 규모.
> 구성: Lightsail 단일 인스턴스(앱 + MySQL 동거) + S3(업로드 서류 / DB 백업).
> 본 문서는 실제 배포를 진행하며 기록한 것으로, `deployment.md` 런북의 실행 결과 + 그 과정에서 발견된 이슈/해결을 담는다.

> **운영 구조 메모**: car-erp는 회사별로 인스턴스·DB·도메인을 개별 운영하는 구조다(멀티테넌트 아님 — 코드 틀만 공유). 이 인스턴스(NEW_CAR_ERP)는 heysellcar 회사용이며, 기존 HEYMAN_ERP 인스턴스를 대체한다. 다른 회사로 확산 시 이 문서가 배포 템플릿이 된다.

> ⚠️ **이 파일은 dev 전용**: CLAUDE.md 규칙대로 `.md`는 dev 브랜치에만 두고 master(운영 서버)에선 제외한다. dev→master 머지 때마다 modify/delete 충돌로 나오면 **삭제 유지**로 해소. 인프라 식별값(IP·SSH 키명 등)을 담으므로 운영 트리에 두지 않는다. 실제 비밀값은 모두 `***` 마스킹.

---

## 0. 인프라 정보 (확정값)

| 항목 | 값 |
|------|-----|
| 클라우드 | AWS Lightsail |
| 리전 | 서울 (ap-northeast-2), 영역 A |
| 인스턴스 이름 | NEW_CAR_ERP |
| 인스턴스 OS | Ubuntu 22.04 LTS |
| 인스턴스 플랜 | 4GB RAM / 2 vCPU / 80GB SSD |
| 고정 IP | `52.79.200.151` (이름: `new-car-erp-ip`) |
| 프라이빗 IP | `172.26.14.119` |
| SSH 키 이름 | `heymanz` |
| SSH 사용자 | `ubuntu` |
| 프로젝트 경로 | `/var/www/car-erp` |
| 배포 브랜치 | `master` |
| 네트워크 | 듀얼 스택 (IPv4 + IPv6) |
| 현재 접속 | `http://52.79.200.151` (도메인/HTTPS 미연결) |

### 방화벽 (Lightsail 네트워킹)

| 애플리케이션 | 프로토콜 | 포트 | 제한 |
|------------|---------|------|------|
| SSH | TCP | 22 | 모든 IPv4 주소 |
| HTTP | TCP | 80 | 모든 IPv4 주소 |
| HTTPS | TCP | 443 | 모든 IPv4 주소 |

- IPv6 방화벽도 동일 규칙 적용. 자동 스냅샷: 활성화.

---

## 1. 설치된 소프트웨어 스택

| 소프트웨어 | 버전 | 비고 |
|-----------|------|------|
| PHP | 8.4.21 | `ondrej/php` PPA 사용 |
| MySQL | 8.0.45 | 동일 인스턴스에 설치 |
| Nginx | 1.24.0 | |
| Composer | 2.9.8 | |
| Node.js | 22.22.2 | |

### PHP 확장

설치한 확장: `fpm mysql gd zip mbstring xml curl bcmath intl dom simplexml`

> ⚠️ **이슈 기록 — 런북 §1.2 확장 목록 불충분**: 런북 §1.2는 `php8.4-xml`만 명시했으나,
> `composer install`이 `ext-dom` 부족으로 실패. 이후 S3 패키지 설치 시 `ext-zip`도 CLI에
> 반영 안 돼 실패. 향후 런북 §1.2 확장 목록에 `dom`, `simplexml`, `zip`을 명시할 것.

```bash
# 확장 설치 (재현용)
sudo apt install -y php8.4-fpm php8.4-mysql php8.4-gd php8.4-zip \
  php8.4-mbstring php8.4-xml php8.4-curl php8.4-bcmath php8.4-intl \
  php8.4-dom php8.4-simplexml
sudo systemctl restart php8.4-fpm
# zip 이 CLI 에 안 잡히면: sudo phpenmod zip && sudo systemctl restart php8.4-fpm
```

---

## 2. 데이터베이스

```sql
CREATE DATABASE car_erp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'car_erp_user'@'localhost' IDENTIFIED BY '***';
GRANT ALL PRIVILEGES ON car_erp.* TO 'car_erp_user'@'localhost';
-- ⚠️ mysqldump 백업용 — PROCESS 권한 필수 (§12 이슈 참고)
GRANT PROCESS ON *.* TO 'car_erp_user'@'localhost';
FLUSH PRIVILEGES;
```

| `.env` 항목 | 값 |
|------------|-----|
| `DB_CONNECTION` | mysql |
| `DB_HOST` | 127.0.0.1 (앱과 MySQL 동거) |
| `DB_PORT` | 3306 |
| `DB_DATABASE` | car_erp |
| `DB_USERNAME` | car_erp_user |
| `DB_PASSWORD` | (별도 보관) |

> ⚠️ **TODO**: 초기 DB 비밀번호가 단순. localhost 전용 접근이라 위험도는 낮으나,
> 운영 안정화 후 강한 비밀번호로 교체 권장:
> `ALTER USER 'car_erp_user'@'localhost' IDENTIFIED BY '새비번';`

> 💡 **다른 회사 배포 시**: DB 유저 생성할 때 `GRANT PROCESS ON *.*`를 처음부터
> 함께 줄 것. 안 주면 mysqldump 백업에서 PROCESS privilege 에러가 난다.

---

## 3. APP_KEY (최우선 — RRN 영구 손실 방지)

- `php artisan key:generate`를 **최초 1회만** 실행 완료. 생성된 키 별도 안전 저장소에 백업 완료.
- `nice_reg_owner_rrn`·`purchase_seller_account`가 이 키로 암호화되므로 **키 재발급 절대 금지**.
- deploy.yml은 `.env`를 건드리지 않음(gitignore) → 자동배포 시 키 보존.

---

## 4. 코드 배포 (런북 §2 수동 1회)

```bash
cd /var/www && sudo git clone https://github.com/wlsdud10075-JIN/car-erp.git
cd car-erp && git checkout master
sudo chown -R ubuntu:ubuntu /var/www/car-erp
composer install --no-dev --optimize-autoloader
npm ci && npm run build
cp .env.example .env
# .env 편집 (§6) → php artisan key:generate (1회) → migrate --force
# → db:seed → storage:link → config/route/view cache
```

> ⚠️ **이슈 기록 (Flux CSS 빌드 실패)**: 최초 `npm run build`가
> `Can't resolve '.../vendor/livewire/flux/dist/flux.css'`로 실패. 원인은 `composer install`이
> `ext-dom` 부족으로 실패해 `vendor/`가 생성 안 된 것. PHP 확장 설치 → `composer install`
> 재실행 → `npm run build` 순으로 해결. Flux는 무료 버전, 라이선스 인증 불필요.

---

## 5. 마이그레이션 이슈 — CHECK 제약 (SQLite↔MySQL 차이)

`2026_05_20_000002_add_sale_required_check_to_vehicles`가 운영 MySQL 8에서 실패,
이후 20여 개 마이그레이션이 전부 Pending 상태가 됨.

**에러:** `Column 'buyer_id' cannot be used in a check constraint ... needed in a foreign key constraint`

**원인:** MySQL 8은 외래 키에 사용 중인 컬럼을 CHECK 제약에 동시 사용 금지. 로컬 테스트는
SQLite로 돌아 그동안 미검출. (런북 §7 "테스트는 SQLite라 미검증분" 경고가 현실화.)

**해결:** 로컬에서 마이그레이션 수정 — CHECK 제약에서 `buyer_id` 참조 제거(+ idempotent DROP),
buyer_id 필수 검증은 애플리케이션 레벨로 이관. dev→master 머지 후 서버 재실행하여 전체 통과.
(commit `77b346a`)

> ✅ **교훈**: 마이그레이션은 SQLite가 아닌 실제 MySQL 환경에서 검증할 것.

---

## 6. .env 운영 설정 (핵심 항목)

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=http://52.79.200.151        # 도메인 연결 후 https 도메인으로 교체 예정
APP_KEY=base64:***                  # 1회 생성 후 고정 (백업 완료)

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=car_erp
DB_USERNAME=car_erp_user
DB_PASSWORD=***

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

# 업로드 서류 → S3 / DB 백업 → S3
VEHICLE_DOCS_DISK=s3
DB_BACKUP_DISK=s3
MYSQLDUMP_PATH=/usr/bin/mysqldump
AWS_ACCESS_KEY_ID=***
AWS_SECRET_ACCESS_KEY=***
AWS_DEFAULT_REGION=ap-northeast-2   # ※ .env.example 기본값 us-east-1 → 서울로 수정함
AWS_BUCKET=heysellcar-erp-docs
AWS_USE_PATH_STYLE_ENDPOINT=false

# 운영 관리자 계정 (ProductionSeeder — db:seed 시 생성, §9 코드 분리 반영)
ADMIN_EMAIL=***
ADMIN_PASSWORD=***
BOSS_EMAIL=***
BOSS_PASSWORD=***

# NICE 차량조회 미들웨어 (연동 완료)
NICE_PROVIDE_URL=***
NICE_PROVIDE_TOKEN=***
```

> `.env.example`에는 `VEHICLE_DOCS_DISK`, `DB_BACKUP_DISK`, `MYSQLDUMP_PATH`,
> `NICE_PROVIDE_*`가 없어 수동 추가했다. **`ADMIN_*`/`BOSS_*`는 2026-05-26 `.env.example`에 반영 완료**(§9 시더 분리). 나머지는 향후 반영 권장.
> `.env` 수정 후에는 반드시 `php artisan config:clear && php artisan config:cache` 재실행해야 반영됨.

---

## 7. Nginx 설정

`/etc/nginx/sites-available/car-erp` — document root `/var/www/car-erp/public`,
`php8.4-fpm.sock` 연결, `client_max_body_size 50M`. 기본 사이트(`default`) 비활성화.
→ `http://52.79.200.151` 접속 확인 완료.

---

## 8. 파일 권한 이슈 (ubuntu vs www-data)

`chown www-data` 후 `ubuntu` 유저로 artisan 실행 시 권한 거부 발생.

**해결 (그룹 권한 정리):**
```bash
cd /var/www/car-erp
sudo usermod -aG www-data ubuntu
sudo chown -R ubuntu:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} \;
# → SSH 세션 재접속 후 적용
```

---

## 9. 시드 정리 (더미 데이터 제거) — 완료

`db:seed`의 `DatabaseSeeder.php`가 더미 데이터(가짜 바이어/차량/영업담당자/포워딩사)와
운영 필수 데이터(국가/항구/설정/관리자 계정)를 함께 주입하던 문제를 정리.

**운영 결과**: 현재 운영 DB에는 관리자 계정 2개(super 1, boss 1)만 존재. 더미 차량·바이어·
영업담당자 모두 제거됨. 관리자 계정 정보는 운영용으로 교체 완료.

**코드 분리 — ✅ 완료** (로컬 작업, commit `dc47da3` → master `bfddb1b`):
- `ProductionSeeder` — 운영 필수만(국가8·항구·설정·관리자 2개). 관리자는 `.env`의
  `ADMIN_*`/`BOSS_*`에서 읽음(`config/seeding.php` 경유, config:cache 안전). 미설정 시 skip+경고.
- `DemoSeeder` — 더미 일체 + 로컬 테스트 관리자. `app()->environment('local')`일 때만.
- `DatabaseSeeder` = 디스패처: ProductionSeeder 항상 + local에서만 DemoSeeder.
- ⇒ 이제 운영에서 `db:seed` 해도 더미 미유입. 다른 회사 배포 시 `.env` ADMIN_*/BOSS_* 만 채우면 됨.
  (상세 = SKILLS/메모리 `project-seeder-contract`)

---

## 10. NICE 차량조회 연동 — 완료

`.env`의 `NICE_PROVIDE_URL` / `NICE_PROVIDE_TOKEN` 입력 완료. ssancar-erp 미들웨어
(`heymancar.com/provide/api/nice-lookup/`) 경유로 차량조회 연동됨. 인증=토큰 헤더(IP 화이트리스트 불필요 확인).

**⚠️ 로컬 작업 — NICE 응답 정제 fix** (commit `7d095a0`): NICE 조회 성공해도 차량 저장이
폼 검증에 막히던 문제 해결.
- **숫자 제원**(전장/전폭/전고/중량/공차중량/승차인원): NICE가 공백·단위 등 비숫자로 보내
  "숫자여야 함" 검증 위반 → 들여올 때 **숫자만 추출, 없으면 빈 칸**으로 정제.
- **주민(법인)등록번호**: ssancar가 **마스킹**(`XXXXXX-*******`)해 전달 → 형식 검증 실패.
  실제 13자리 형식일 때만 기입, 마스킹이면 **미입력(빈 칸 → 서류엔 수기 입력)**.
  ※ 자동 기입 원하면 ssancar(provide 앱)가 마스킹 없이 반환하도록 그쪽 수정 필요.

---

## 11. S3 연동 — 완료

### 11-1. S3 버킷
- 버킷: `heysellcar-erp-docs` (서울 리전, 퍼블릭 액세스 전체 차단, 버전 관리 활성화, SSE-S3)
- 라이프사이클 규칙 `db-backup-expire`: 접두사 `db-backups/`, 현재 버전 90일 후 만료
  (업로드 서류 `vehicles/`는 규칙 미적용 → 영구 보관)

### 11-2. IAM
- IAM 사용자 `car-erp-s3-user` 생성 (콘솔 액세스 없음, 프로그램 접근 전용)
- 인라인 정책 `car-erp-s3-policy`: `s3:PutObject/GetObject/DeleteObject/ListBucket`,
  리소스는 `heysellcar-erp-docs` 버킷 ARN 한정
- 액세스 키 발급 → `.env`의 `AWS_*`에 입력. 키 CSV 별도 보관.

> Lightsail 인스턴스는 EC2 IAM Role을 못 붙이므로, IAM 사용자 액세스 키 방식 사용 (런북 §4 방식).

### 11-3. 코드 쪽 선결 과제 (해결됨, 로컬 작업)
- **S3 드라이버 패키지 미설치**(`league/flysystem-aws-s3-v3`)였음 — 업로드 시 "driver not found".
  로컬에서 `composer require league/flysystem-aws-s3-v3 "^3.0"` → dev→master → 서버 `composer install`. (commit `41dcefa`)
- **표시 URL = 서명 URL**: 버킷이 퍼블릭 차단이라 `->url()` 은 403. `App\Support\VehicleDocUrl::for()`
  단일 헬퍼로 **private S3면 15분 임시 서명 URL(temporaryUrl), 로컬 public이면 일반 URL** 분기. (commit `41dcefa`)
- ⚠️ 서버에서 직접 `composer require` 하면 deploy.yml의 `git reset --hard`에 덮여 사라짐.
  반드시 git(dev→master)을 거쳐야 함.

### 11-4. 검증 완료
- tinker로 S3 put/exists/delete 테스트 → 전부 `true`
- car-erp 화면에서 차량 등록 → 사진·서류 업로드 → S3 `vehicles/{id}/` 객체 생성 확인
- 사진 표시·우클릭 저장·서류 다운로드 모두 정상 동작 확인

> ⚠️ **TODO (선택)**: S3 폴더 구조가 `vehicles/{차량id}/` 라 S3 콘솔에서 직접 보면
> 어느 차량인지 식별 어려움. 동작상 문제는 없음(DB가 차량↔경로 매핑). 필요 시
> `vehicles/{id}_{차량번호}/` 형태로 코드 변경 가능.

---

## 12. DB 일일 백업 — 완료

### 12-1. cron 등록
```bash
crontab -e
# 추가:
* * * * * cd /var/www/car-erp && php artisan schedule:run >> /dev/null 2>&1
```
→ `db:backup`이 매일 03:00 실행 (스케줄은 `routes/console.php`에 등록됨).

### 12-2. PROCESS 권한 이슈 (해결됨)
- 최초 `db:backup` 시 `mysqldump: Error: ... PROCESS privilege` 발생.
- 원인: `car_erp_user`에 `PROCESS` 권한 없음 (mysqldump tablespaces 덤프 시 필요).
- 해결: `GRANT PROCESS ON *.* TO 'car_erp_user'@'localhost';` → 에러 해소.

### 12-3. 검증
- `php artisan db:backup` 수동 실행 → 로컬 `storage/backups/db/`(약 71KB .sql) +
  S3 `db-backups/` 양쪽 생성 확인.
- ⬜ cron 자동 실행 검증: 익일 03:00 이후 `ls -la storage/backups/db/`로 자동 생성분 확인 필요.

---

## 13. GitHub Actions 자동배포 — 설정 완료

### 13-1. 배포용 SSH 키
- 서버에서 `ssh-keygen -t ed25519 -f ~/deploy_key` 생성.
- 공개키를 `~/.ssh/authorized_keys`에 등록, 개인키는 GitHub Secret에 등록.

### 13-2. GitHub Secrets (저장소 → Settings → Environments → Production)
| Secret | 값 |
|--------|-----|
| `DEPLOY_HOST` | `52.79.200.151` |
| `DEPLOY_USER` | `ubuntu` |
| `DEPLOY_SSH_KEY` | 배포용 개인키 (BEGIN~END 전체) |
| `DEPLOY_PORT` | `22` |
| `DEPLOY_PATH` | `/var/www/car-erp` |

### 13-3. 서버 sudo 설정
deploy.yml의 `sudo systemctl reload php8.4-fpm` 무패스워드 실행을 위해:
```bash
echo "ubuntu ALL=(ALL) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm" \
  | sudo tee /etc/sudoers.d/deploy-fpm
sudo chmod 440 /etc/sudoers.d/deploy-fpm
```

### 13-4. deploy.yml 확인
- `.github/workflows/deploy.yml` 검토 완료. environment `Production`, php-fpm 서비스명
  `php8.4-fpm`, 경로 `/var/www/car-erp` 모두 우리 환경과 일치 — 수정 불필요.
- 배포 스크립트: `artisan down → git reset --hard → composer install → npm ci →
  npm run build → migrate --force → 캐시 3종 → storage:link → php-fpm reload →
  queue:restart → artisan up`.
- ⚠️ 배포 중 `artisan down`으로 1~3분 점검 화면 노출됨(무중단 아님). 업무 시간 외 배포 권장.

### 13-5. 첫 자동배포 — ✅ 검증 완료 (2026-05-26)
- NICE fix 코드(`3b8b051`)를 dev→master 머지(`8f82448`)·push 한 것이 **첫 자동배포**였고
  **성공**: GitHub Actions `deploy #6`, 커밋 `8f82448`, **20초** 만에 초록 완료.
- 즉 master push → GitHub Actions → 서버 SSH 배포(`git reset --hard` → composer/npm →
  migrate → 캐시 → fpm reload → up) 파이프라인 **정상 작동 확인**.
- 이후로는 **dev→master 머지만 하면 자동 배포** (수동 `git pull` 불필요).

---

## 14. 미해결 / 다음 작업 (TODO)

### 14-1. 도메인 + HTTPS — ✅ 완료 (2026-06-11)
`https://heysellcar.com` + `https://www.heysellcar.com` 운영 라이브.

**전환 절차 (실제 수행)**:
1. **Lightsail 콘솔에서 도메인 이전** (heysellcar.com이 Lightsail DNS 관리 → 등록대행사 작업 불필요):
   - 구 **HEYMAN_ERP**(`3.34.215.235`) 도메인탭 → `heysellcar.com`·`www` 할당 🗑 해제.
   - **NEW_CAR_ERP**(`52.79.200.151` 고정IP) 도메인탭 → 도메인 할당: apex + www, **고정 IP 주소(IPv4)** 선택. (IPv6 AAAA는 미설정 — certbot IPv6 검증 함정 회피)
   - 방화벽 IPv4·IPv6 모두 80·443 열림 확인.
2. **서버**: nginx `server_name`에 `heysellcar.com www.heysellcar.com` 추가(IP 유지) → reload → `apt install certbot python3-certbot-nginx` → `certbot --nginx -d heysellcar.com -d www.heysellcar.com --redirect` (Let's Encrypt, 만료 2026-09-09, **자동갱신**, http→https 301 자동) → `.env` `APP_URL=https://heysellcar.com` + `SESSION_SECURE_COOKIE=true` → `php artisan config:cache`.

**교훈/주의**:
- **리디렉트 루프 없음** = nginx가 fastcgi 직결(`location ~ \.php` 에 `include fastcgi_params` → `fastcgi_param HTTPS $https`)이라 Laravel이 https 자동인식. **TrustProxies/forceScheme 불필요**(코드 무변경). 단 추후 **Cloudflare/LB를 앞에 두면 그땐 TrustProxies + forceScheme 필요**.
- 순서 = DNS→cert→APP_URL/secure쿠키. **cert 동작 확인 후에** APP_URL을 https로(전에 바꾸면 깨짐). SESSION_SECURE_COOKIE도 cert 후(전에 true면 http 로그인 깨짐).
- 자동배포(dev→master)는 `.env`/nginx 안 건드리고 `config:cache`만 → **https 유지**. APP_KEY 불변(RRN 안전).
- 구 HEYMAN_ERP(`3.34.215.235`)는 도메인에서 떨어짐(사용자: 죽어도 OK). `http://52.79.200.151` 직접접속도 계속 가능.
- nginx 설정 `.bak.YYYYMMDD_HHMMSS` 백업 보존.

### 14-2. 런북 §7 기능 점검 (일부 미완)
- ✅ 차량 등록, 서류·사진 S3 업로드/표시/다운로드
- ✅ NICE 조회 후 저장(숫자 제원·마스킹 RRN 정제 fix 적용)
- ⬜ 차량 force-delete 시 `vehicle_photos` FK cascade (런북이 "SQLite 미검증분"으로 지목)
- ⬜ 서류 9종 + 다중차량 선적 다운로드
- ⬜ 익일 03:00 후 자동 백업 1건 생성 확인 (cron 동작 검증)

### 14-3. 시더 코드 분리 — ✅ 완료 (§9 참조)
ProductionSeeder / DemoSeeder 분리 + 환경 분기 코드 완료(commit `dc47da3`). 운영 재시딩 절차는 §9.

### 14-4. 기타 보안 정리 (선택)
- MySQL 비밀번호 강화 (현재 단순, localhost 전용이라 위험도 낮음)
- 루트 계정 액세스 키 비활성화/삭제 (IAM 대시보드 보안 경고)
- 자격증명(AWS 키·DB 비번·NICE 토큰)을 비밀번호 관리자에 통합 보관
- 채팅 등에 노출된 NICE 토큰은 운영 안정화 후 ssancar에서 재발급 고려

---

## 15. 진행 상태 요약

| 단계 | 상태 |
|------|------|
| Lightsail 인스턴스 + 고정 IP + 방화벽 | ✅ 완료 |
| 소프트웨어 스택 (PHP 8.4 / MySQL 8 / Nginx / Node 22) | ✅ 완료 |
| DB / 유저 생성 (+ PROCESS 권한) | ✅ 완료 |
| 코드 clone + composer + npm build | ✅ 완료 |
| APP_KEY 생성 + 백업 | ✅ 완료 |
| 마이그레이션 (CHECK 제약 이슈 해결 포함) | ✅ 완료 |
| Nginx 설정 + 사이트 접속 (`http://52.79.200.151`) | ✅ 완료 |
| 파일 권한 정리 | ✅ 완료 |
| 더미 시드 정리 (+ 코드 분리 ProductionSeeder/DemoSeeder) | ✅ 완료 |
| NICE 차량조회 연동 (+ 응답 정제 fix) | ✅ 완료 |
| S3 연동 (버킷·IAM·드라이버·서명 URL·검증) | ✅ 완료 |
| DB 백업 cron | ✅ 완료 (자동 실행 검증은 익일) |
| GitHub Actions 자동배포 | ✅ 완료·검증됨 (deploy #9, `f6028ef` — §19. 마이그 동반 첫 배포, SoftDeletes deleted_at 운영 적용) |
| 도메인 + HTTPS | ✅ 완료 (2026-06-11, `https://heysellcar.com` + www, Let's Encrypt 자동갱신) — §14-1 |
| 런북 §7 기능 점검 (잔여분) | ⬜ 예정 |

---

## 16. 관련 문서

- 런북(지침): `docs/operations/deployment.md`
- APP_KEY 관리: `docs/operations/key-rotation.md`
- NICE 미구현 2건: `docs/nice-followup-items.md`
- 메모리: `project-deployment` · `project-seeder-contract` · `project-db-tier-mismatch` · `project-review-md-remediation`

---

## 17. deploy #7 — Review.md 멀티에이전트 리뷰 보안·회계 수정 (2026-06-09)

바탕화면 `Review.md`(7부서 멀티에이전트 코드리뷰) 검증 후 보안·자금 직결 항목 수정 → 운영 배포.

**반영 항목** (master `b4ec780`→`91595bf`):
- #3 문서 다운로드 RRN IDOR — `VehicleDocumentController` 소유권 가드 (`User::canScopeVehicle` 단일출처)
- #4 차량 `delete`/`save(편집)` 스코프 재인가
- #2 영업 cashflow `$salesmanId` `#[Locked]`
- #1 paid 정산 무가드 삭제 차단 (`Settlement::deleting`)
- #6 매입미지급 KPI `confirmed_at` 필터 누락 보정
- #7 `deploy.yml` 안전화 — 빌드를 `down` 이전 + `trap 'artisan up' EXIT`(점검모드 갇힘 방지). **이번 배포부터 적용**
- #8 CI 트리거 브랜치명 `develop/main`→`dev/master` 교정

**배포 방식**: master가 dev와 분기(`.md` 제외 관리)돼 있어, 격리 `git worktree`에서 7커밋 **cherry-pick(`.md` 0건 누출, code-only)** 후 `deploy-tmp:master` fast-forward push. 단순 merge는 그동안 제외한 `.md` 수십 개를 운영 트리로 끌고 오므로 금지 — cherry-pick이 `.md` 제외를 자동 보장.

**검증**: GitHub Actions **deploy/tests/lint 3개 워크플로우 전부 success** (tests=SQLite 풀스위트 통과, 2m52s / lint=pint 통과, Flux secrets 이미 설정됨). 배포 직후 `/up`=200·루트=302. 로컬 544 테스트 통과.

**남은 보류**: #5 환율0(운영 CHECK가 이미 방어, 미수정) / #8 후속 CI MySQL 8 서비스 컨테이너 / #1 SoftDeletes(글로벌 스코프 영향, 추후).

---

## 18. deploy #8 — Review2(2차검증) 항목 A감사·D·C (2026-06-09)

바탕화면 `Review2.md`(2차 검증 + 사외이사 교차검증) 반영. 검증리포트2 = `car-erp-검증리포트2.html`.

**반영 항목** (master `91595bf`→`22a2d3e`):
- **A(감사 편입)** — `Settlement::AUDITED_COLUMNS`에 `settlement_ratio`·`per_unit_amount`·`other_deduction` 추가. paid 이후 금액 수동 조정을 audit_logs에 기록. ⚠️ **immutable hard-lock은 미채택** — 사내직원 차등정산(총마진 ≤100만=10만/≥100만=20만/>1억=25%)을 수동 운용하는 게 의도된 정책이라 잠그면 충돌(잠그지 않고 추적만).
- **D(배포 안전화 정제)** — `deploy.yml`: trap 제거 → 단계별 명시 처리. 빌드 실패=사이트 유지 / **migrate 실패=점검모드 유지+에러+exit**(half-migrated 서빙 방지) / 성공=up. **배포 직전 `db:backup` 스냅샷**(복구점). 실측: 이번 배포에서 백업 `car_erp-20260609_165618.sql`(241KB) 생성 확인.
- **C(MySQL CI)** — 전체 스위트는 SQLite 전용 코드(PRAGMA 30파일)라 유지하고, `tests.yml`에 **별도 `mysql-check` 잡** 추가(MySQL 8 서비스 → `migrate` 운영 동형 검증 + `MysqlCheckConstraintTest`로 chk_sale_required 검증, #5 방어 CI 보증). mysql-check 잡 success 확인.

**검증**: deploy/tests(ci+mysql-check)/lint 3워크플로우 success. `/up`=200. 로컬 545 통과+1 skip(MySQL 전용).

**남은(낮음)**: B(Settlement SoftDeletes) / E(이월 stranding·환율실패 close 강행) / 조사2건(권한변경 세션무효화·종결상태 동시성). #5는 C(mysql-check)가 검증 커버.

---

## 19. deploy #9 — Review2 항목 B·E (2026-06-09)

**반영 항목** (master `22a2d3e`→`f6028ef`, **마이그레이션 동반 첫 배포**):
- **B(SoftDeletes)** — `settlements.deleted_at` 마이그(`2026_06_09_000001`) + `Settlement use SoftDeletes`. pending/calculating 삭제는 복구 가능(withTrashed), deleting 가드는 confirmed/paid/closed 여전히 차단. 데모·임포트는 forceDelete() 사용이라 무영향.
- **E1(외화 close 가드)** — `closeSecondarySettlement`: 외화 차량 환율 조회 실패 시(calculateExchangeDifference null) 마감 차단. null 환차로 잠겨 환차익/손 영구 누락되던 문제 해소. KRW는 환율 없이도 마감.
- **E2(이월 리포트)** — `settlements:carryover-report {--stranded}` 명령. 영업담당자별 미흡수 이월 가시화(퇴사자 stranding ⚠ 마킹). 미흡수분 처리(상계/지급/소멸)는 운영 정책 결정(읽기 전용).

**D 경로 실증** (마이그 동반 첫 배포): db:backup `car_erp-20260609_205111.sql`(244KB) → down → migrate `add_soft_deletes_to_settlements 33.43ms DONE` → up → /up=200. mysql-check 잡이 새 마이그를 MySQL 8 적용 사전 검증.

**검증**: deploy/tests(ci+mysql-check)/lint 3워크플로우 success. 로컬 550 통과+1 skip. 테스트 5건 추가.

**Review/Review2 잔여**: A hard-lock(차등 수동운용 정책상 미채택) · E2 auto-sweep(정책 미정) · 조사2건(세션무효화·동시성, 낮음)뿐. 실행 항목 사실상 전부 완료.

## 20. deploy #10 — 연동 B 수신측 (board → car-erp purchase-sync) (2026-06-15)

**반영** (master `53f2cd1`→`5d127d2`, cherry-pick 3커밋 `5f97271`·`17edf53`·`5d127d2`, 마이그레이션 동반):
- `POST /api/internal/purchase-sync` — board(매입보드)가 won 낙찰차를 car-erp 매입 재고로 단방향 push 수신. HMAC(`X-Board-Signature`) + vehicle_number 멱등 + 영업 매칭 + NICE(vehicle_number+owner_name)로 VIN 채움 + payee→매입탭 정산계좌(암호화) + 기본 기타비용 자동기입.
- 신규 컬럼 마이그 `2026_06_15_000001_add_purchase_sync_columns_to_vehicles`(purchase_source·c_no, additive nullable).
- 수신 스펙(권위) = `docs/integration/purchase-sync-receiver.md`. 구현·계약·확정사항 전부 거기.

**시크릿 세팅** (2026-06-15): 운영 car-erp `.env CAR_ERP_HMAC_SECRET` 교체 + `config:cache` 완료 (값은 .env/AWS 폴더에만 보관 — 문서에 평문 금지). `.env.bak.hmac-20260615-124804` 백업 존재. APP_KEY 미변경.

**안전밸브 상태**: car-erp 수신측은 켜졌으나 **board 운영 `.env`(CAR_ERP_BASE_URL + CAR_ERP_HMAC_SECRET) 세팅 전까지 데이터 안 흐름**(board Job no-op). 양쪽 시크릿 일치 시 활성.

**⏭️ 다음 세션 (내일 이어서)**:
1. **board 운영 서버 `.env`** 세팅 (board 세션·board repo) — `CAR_ERP_BASE_URL=https://heysellcar.com` + `CAR_ERP_HMAC_SECRET`(car-erp와 동일) + `config:cache`.
2. **운영 end-to-end**: board에서 차 하나 won → 운영 car-erp 자동 생성 확인 (vehicle_id 응답·담당자 매칭·기본비용).
3. board가 보내는 `salesman_email`은 **car-erp 등록 영업 이메일**이어야 매칭(아니면 `car_erp_salesman_id`). board 계정 이메일(admin@board.test 등)과 다름 — 로컬 e2e에서 확인된 식별자 정책.
4. (선택) 시크릿을 랜덤 강한 값으로 교체 — 양쪽 동시 + 각자 config:cache.

## 21. 운영 PHP 업로드 한도 2M→40M (2026-06-19, 배포 아님·서버 설정)

**증상**: 운영(heysellcar.com)에서 차량 사진 업로드 시 **1.5MB는 되고 2MB·3MB는 "photoUpload 업로드에 실패" / 조용히 누락**. 로컬(8001)은 40M라 정상. 앱 검증은 `max:10240`(10MB)·nginx `client_max_body_size 50M`라 둘 다 원인 아님.

**원인**: 운영 PHP-FPM `php.ini`가 **기본값 `upload_max_filesize=2M`·`post_max_size=8M`**. 정확히 2M 선에서 잘림. (사진뿐 아니라 2MB↑ 모든 첨부·서류 동일 차단이었음.)

**조치**: `/etc/php/8.4/fpm/php.ini` → `upload_max_filesize=40M`·`post_max_size=40M`(로컬과 동일) 후 php-fpm 재시작.

**⚠️ 함정(실측)**: `sudo systemctl restart php*-fpm` 의 **glob 이 실제 유닛 `php8.4-fpm.service` 를 매칭 못 해 no-op**(그런데 exit 0·"OK" 출력). php.ini 는 40M인데 FPM 마스터는 부팅 시점 2M 유지 → "파일은 40M·동작은 2M". **정확 유닛명 `sudo systemctl restart php8.4-fpm.service` 로 재시작**해야 반영. 검증 = webroot 임시 `phpinfo` 프로브를 **https 경로(`curl -k --resolve heysellcar.com:443:127.0.0.1`)**로 찍어 `ini_get` 확인 후 즉시 삭제(http 는 301 리다이렉트라 값 못 봄).

**교훈**: ① ubuntu 사용자(Bitnami 아님), PHP 8.4. ② 서버 ini 변경 후 **반드시 실 HTTP 경로로 적용값 검증**(파일 grep 만으론 마스터 캐시 못 잡음). ③ glob 유닛 재시작 금지 — 정확 유닛명.

## 22. deploy #11 — board 영업포털 (Phase A/B/C + 선적요청 후단) (2026-06-19)

**반영** (master `8d4dc98`→`4d0ccac`→`8471990`, 자동배포 2회 success):
- board 읽기 API(`VerifyBoardReadHmac`·`SalesmanResolver`·`InternalPortalController` finance/receivables/sales/purchases/settlements/**by-buyer**) + 선적요청(`ShippingRequestController` shippable/store/cancel) + 서류 프록시(선적4종) + **선적요청 화면**·차량관리 ids 딥링크·**사이드바 7그룹 트리**.
- 마이그 3종 Ran: `create_shipping_requests_table`·`add_board_source_to_document_access_logs`·`add_batch_id_to_shipping_requests`(additive, 운영 데이터 없음).
- 권위 스펙 = `docs/integration/board-portal-api.md`.

**⚠️ 배포 함정(실측, 재발방지)**: 1차 push 가 **stale `origin/dev`** 머지라 세션 9커밋 누락(by-buyer·사이드바·batch_id·선적요청 화면 전부 빠짐) → 운영 검증서 발견(`git show origin/master:...|grep`) → `git push origin dev` 후 재머지·재배포(`8471990`)로 복구. **교훈: dev→master 전에 반드시 `git push origin dev` 먼저(origin/dev 최신화) — 로컬 dev가 origin보다 앞서면 머지가 옛 코드 배포.**

**시크릿**(2026-06-19): 운영 `.env CAR_ERP_READ_HMAC_SECRET` 설정 + `config:cache`. 서명요청 검증 = 403(HMAC통과·영업없음)로 동작 확인. `.env.bak.readsecret-*` 백업. ⚠️ **값이 약함 → 강한 랜덤으로 교체 권장**(board 세팅과 동시). board 운영 `.env`에 동일값 + `CAR_ERP_BASE_URL=https://heysellcar.com` 설정 시 연동 활성.

## 23. deploy #12 — 통관SET 서류 보강 (2026-06-19)

**반영** (master `8471990`→`169707e`, 자동배포 success):
- ① 차량등록증 자동차등록번호 `reg_cert_number` 컬럼 + 기본정보 탭 2열 입력 → ClearanceSet G3(한글/영문등록증).
- ③ 구매리스트 I6 차종 영문변환 수식 교정(템플릿 "중형승용"→"승용 중형" 실데이터 매칭, system+karaba 바이너리).
- ⑤ 차량인보이스 A3 상호 첫 줄 = 기능설정 브랜드 대문자(DocumentFiller brandHeader).
- 마이그 `add_reg_cert_number_to_vehicles` [14] Ran. 사이트 302 정상.
- ④ H13 연비는 미반영(jin 미들웨어 연비 조사중). ⑤ 다른서류 확장 보류.

## 24. deploy #13 — 양식 유령열 + 도장/서명 오버레이 + 연동 B v2 첨부 + 연비 (2026-06-22)

**반영** (master `169707e`→`0f6b657`, 자동배포 트리거). dev→master = **.md 제외 path cherry**(23 코드파일, `git checkout origin/dev -- . ':(exclude)*.md'`).

- **매입 3종 양식 유령 열 제거**: 말소신청서·말소계약서·위임장이 256열마다 반복되는 `<col>` 잔재(→16384열)라 다운로드 시 PhpSpreadsheet 가 펼쳐 시트범위 폭발(A1:WVX)→엑셀 "복구"→열너비 리셋→**정렬 흐트러짐**. `scripts/strip-phantom-columns.py`(zipfile 로 `<cols>`만 외과수술, 이미지·서식 byte 보존) system+karaba 6파일.
- **도장·서명 업로드 오버레이**: 기능설정 "도장·서명"(super)에서 회사(`template_set`)별 서명/직인 업로드 → `DocumentFiller::applyStamps` 가 생성 시 양식 앵커에 오버레이(원본비율 fit·PNG 투명 보존·선적 removeRow 동반이동). 미업로드=양식 기본 유지. 직인 목표 160pt(jin 실측). 6서류(말소계약서 A60·판매인보이스 B36·컨/로로 계약서 B59·선적인보이스 H115/H55). 회사정보는 이미 텍스트 셀이라 합성블록 제거해도 유지. ⚠️ karaba 가 SSANCAR 직인 찍던 버그 → karaba 직인 업로드로 해소.
- **연동 B v2 — 차량 첨부(사진/서류) 수신**: board 가 `won→synced` 시 `attachments[]`(공유 S3 키) 전송 → `vehicle_photos`(기본정보탭, 최대10·결정적 target dedup) 연결. S3=(B)서버사이드 복사. **소스디스크 분리**(`config filesystems.purchase_sync_inbound_disk`, 운영 미설정=같은 s3 서버복사 / 로컬 `board_inbound`+`BOARD_STORAGE_PATH` 브리지). `contract_version` 1·2 수용(전방호환). 승인=purchase-sync 위 신규변경(대표영역)이나 대표부재+근거로 **Jin 권한 진행**(문서 명시). 권위=`docs/integration/purchase-sync-receiver.md`. ⚠️ **board 송신(v2)은 board 세션에서 배포 필요**(car-erp 받는쪽만 완료). 로컬 e2e 확인됨(board 브리지).
- **연비**(NICE `fuelCnsmpRt`) 매핑 — 보류분 함께 배포(저위험: NICE 미전송 시 빈값 graceful).
- **마이그레이션 없음**(스키마 무변경 — vehicle_photos 재사용). 전체 **673 통과**.

## 25. deploy #14 — 매입/판매 잔금 검증 메시지 한글화 (2026-06-22)

**반영** (master `0f6b657`→`cc7eb96`, 자동배포). 운영서 매입 잔금 입금일 누락 시
검증 메시지가 `purchaseBalancePayments.0.payment_date은(는) 필수…` 로 **영어 필드명 노출**.
원인 = `:attribute` 한글 라벨 미매핑. `$attributes` 에 매입/판매 잔금 4개(amount·payment_date)
라벨 + `vehicle.attr` 키(ko/en) 추가 → "매입 잔금 입금일은(는) 필수 입력 항목입니다."
마이그 없음. (검증 동작 자체는 정상 — 입금일 필수는 미지급 계산 정확성 C2.)

## 26. deploy #15 — 정산 데이터 정리 (import 일괄생성 146건 삭제) (2026-06-22)

**반영** (master `cc7eb96`→`7c2b4f8`, 자동배포, 코드 2파일만). 운영 정산 146건이 전부
`paid+closed`(ratio 50%)로 잘못 적재된 문제 정리. 원인 = `vehicles:import --with-payments`
가 판매가>0 전 차량에 CK(정산여부) 무시하고 정산 일괄 생성 → 진행중 차량까지 회계잠금
(96더5119 등 환율/판매가 수정 불가). 마이그 없음.
- `settlements:purge-import [--apply]` 신설 — import 정산(note=`import — %`) forceDelete +
  refreshCaches, dry-run 기본. 입금이력 보존. `scripts/audit-settlement-ck.php`(xlsx CK 대조).
- 실행: 사전 `db:backup`(car_erp-20260622_171207.sql 799KB + S3) → dry-run 146건 →
  `--apply` 146 삭제·캐시 146대 재계산·정산 잔여 0. **96더5119 회계잠금 해제 검증 완료.**
- 다음: Part B(사내직원 차등 tier) 구현 후 CK='정산' 101대(G2 71+G4 30) 올바른 금액 재산정.
  핸드오프 = `docs/operations/settlement-data-remediation-2026-06-22.md`.

## 27. deploy #16 — 서류/통관 보강 + 회사 양식 토글 + 도장 XY 씬 (2026-06-23)

**반영** (master `7430179`→`4eb9777`, 자동배포 success 31초, heysellcar.com 200). dev 7커밋
cherry-pick(.md 제외). 마이그 없음.
- 차량 첨부 미리보기 라이트박스(이미지·PDF).
- 통관SET: 컨사이니 블록에 이메일·전화·담당자 추가, 구매리스트 D14=B14(컨사이니 미러),
  연비 H13 매핑(NICE fuelCnsmpRt→nice_spec_fuel_efficiency→등록증 F31 cascade), 정부직인 보존
  (등록증/말소증 빨간직인=대한민국 공인직인, 회사도장 슬롯에서 제외), 대한민국/Republic of Korea
  텍스트 복원 + 등록증/말소증 Gridlines OFF.
- **회사 양식 세트 토글**(기능설정 super): SSANCAR/HEYMAN/KARABA. `Setting::companyTemplateSet()`
  단일출처(DB 토글>.env fallback). `resources/templates/heyman/` 9종 신설(jin _HEYMAN rebrand 11셀+
  A1 HETMAN오타교정, 은행정보 HEYMAN/180-012-458342). `scripts/generate-heyman-templates.php`.
- **도장/서명/로고 업로드 + 슬롯별 XY위치·크기 조정 씬**: `StampSlots` 레지스트리(서류별 슬롯·서브시트),
  `applyStamps` 재작성(role 이미지 재사용+`stamp_pos_*` offset), 로고 역할 추가, 도장 미리보기 S3
  서명URL(`VehicleDocUrl`). 선적 도장이 fillMulti removeRow 트림 따라 이동 검증(단일/다중).
- NICE 조회 성공/실패 토스트 + 미들웨어 실제 사유 노출(E901 소유주명 불일치 등). 기존 "HTTP 400"만 뜨던 것.

## 28. deploy #17 — 미입금 우회 선적/B/L 분리 + 도장 미리보기 S3 수정 (2026-06-23)

**반영** (master 자동배포, dev `3f362c5`·`911863c` cherry-pick). **마이그 있음**(enum 'bl' 추가).
- 미입금 우회 stage 분리: `'bl'`(B/L 발행 G1 100%) 신설, `'dhl'` 폐기. 선적 우회('shipping', C5 50%)
  만으론 B/L 발행 안 뚫림 → 별도 'bl' 승인. enum 비파괴 마이그('dhl' 보존, 운영 override 0건 확인).
  승인 UI=통관 진입/선적 진입/B/L 발행. 상세=메모리 `project-bl-gate-100-decision`.
- 도장 미리보기 운영 S3 깨짐 수정(`VehicleDocUrl` 임시 서명URL). 업로드·서류 반영은 원래 정상이었음.
- 전체 684 테스트 통과(분리 검증 신규 포함).

> ⚠️ heyman 운영 적용 잔여: 기능설정에서 회사=HEYMAN 선택 + heyman 직인/서명/로고 업로드·XY조정
>   (회사 토글·도장은 DB 데이터라 서버별 — 로컬 설정 운영 미전파).

## 29. ssancar·karaba PHP 업로드 한도 2M→40M 소급 (2026-07-18, 배포 아님·서버 설정)

**증상**: karaba(karaba-erp.com)에서 수출신고서·차량사진 업로드가 될 때 안 될 때 반복 + "미첨부" 모달. §21(heyman 2026-06-19)과 **동일 원인**.

**원인**: §21 fix가 heyman 서버에만 수동 적용됐고 **ssancar·karaba 로 전파 안 됨**(karaba 2026-06-14·ssancar 2026-06-27 구축, §21은 6/19). 읽기전용 확인 결과 **ssancar·karaba 둘 다 `upload_max_filesize=2M`·`post_max_size=8M`**(우분투 기본). heyman 은 40M(정상). 2MB↑ 파일이 PHP-FPM 레벨에서 잘려 Livewire 훅 미발동 → 앱은 "미첨부"로 정직 표시(코드 버그 아님).

**조치 (2대)**: `/etc/php/8.4/fpm/php.ini` → `40M/40M` (백업 `.bak-20260718`) → `sudo systemctl restart php8.4-fpm.service`(정확 유닛명) → **HTTPS phpinfo 프로브로 런타임 실측 검증**(`upload=40M post=40M` 확인) → 프로브 삭제. 두 대 모두 성공.

**재발방지**: `scripts/karaba-1-stack.sh` 에 php.ini 40M sed 추가(신규 서버 자동) + 본 체크리스트에 항목 추가. ssancar(대물량) 정식 배포 시에도 이 스크립트 경로면 자동 반영.

## 2026-09-24 — ssancarerp 서버 이전 (8GB → 4GB, 배포 아님·인프라)

구 인스턴스(8GB, ip-172-26-0-226) → 새 `New_Ssancar_Erp`(4GB/2vCPU/80GB, ip-172-26-11-155). **고정 IP `54.116.7.83` 재할당**이라 도메인·DNS·NAS·`DEPLOY_HOST`·NICE 화이트리스트 무변경. 다운타임 ≈6분. WireGuard(`wg-carmodoo`)·Tailscale(`ssancarerp-server-new`)·letsencrypt·supervisor 2·cron 3·백업 스크립트 3 이식. 구 Django(`ssancar-erp.service`)는 새 서버에 없음(`/provide/` 잔여 경로 → 404, nice-lookup 은 PHP). GH `deploy-ssancar` 재실행 success(sha `7bf9279`). 계획·정정·실행 = `ssancarerp-server-migration-runbook.md` §2-B · `ssancarerp-server-migration-commands.md` 「실행 후기」. 구 인스턴스는 점검모드 정지 → **10/1 이후 삭제**.

## 2026-10-06 (2차) — 정산씬 개편 9커밋 배포 `3405967d` (3사 동시)

- **내용**: 기본급만 줄(`a09a0e8a`) · 귀속월 드롭박스(`c33c795d`) · 미수 있어도 2차 마감 + 마감 차량 미수 남은 동안 신규 잔금 열림(`985bc06a`) · 「2차 가능/비용 대기」 + 매입취소 정산 단계(`575ef506`) · 2차 차액 분해·엑셀(`05bd7a9c`) · 목록 「상태/2차 정산/작업」 3칸(`f55934c0`) · 메모·문구(`573ff9b2`) · **미청산 이월 → 월배치 자동 조정 줄**(`1c574257`, 후속 `0d2d4e3e`). master cherry-pick 9개, dev 와의 앱 코드 잔차 = 미승인 `NotifySend.php` 1건.
- **검증**: 로컬 전체 3,190 통과·실패 7 = GD. deploy 런 `37434431147` 잡 5개 success(tests/ci · mysql-check · deploy · deploy-ssancar · deploy-karaba). 3사 sha `3405967d` 일치 · 마이그 3개 Ran · maintenance OFF · login 200 ×3(외부 curl; ssancarerp 서버 내부 자기 도메인 curl 은 000 = 루프백) · 배포 후 ERROR 0.
- **배포 뒤 작업**: `settlements:backfill-secondary-ready --apply` — ssancarerp 431 → **2차 가능 46 · 비용 대기 385**(재실행 0건) · heymanerp 61 → 0 · karabaerp 0 → 생략.
- **운영 수동(같은 날, 승인·감사로그)**: ssancarerp 정산 #6628(14더3753)·#6676(383오6259) 귀속월 07→09 · 66더1784 매입취소 손실 반영 도장(9/10 배치 #2 승인시각).
- **다음 배치(10/10)에서 볼 것**: 제출 모달 「미청산 이월 자동 반영」 줄(ssancarerp 6명, −460,679 중 − 는 그 달 지급액까지만). 실무자에게 **이월 수동 조정 중복 금지** 안내.

## 2026-10-07 — 월배치 승인요청 재전송 버튼 + 발송 뱃지 `e5350d88` (3사 동시)

- **내용**: 월배치 승인 대기 카드에 「📨 승인요청 재전송」(관리·업무관리자만, 현재 승인 계단에게만, 링크 새로 생성, 10분 잠금, 감사로그 `payout_request_resent`) + 버튼 옆 뱃지 초록 「발송성공」/빨강 「발송실패」. 알림톡 템플릿 무변경. 컬럼 `settlement_payout_batches.request_notified_at` 1개. cherry-pick 5(`945d330c` `da993efd` `bce717de` `bc74d84f` `3f981436`).
- **검증**: deploy 런 `37565138200` 잡 5개 success · 3사 sha `e5350d88` · 마이그 Ran · maintenance OFF · login 200 ×3 · 오늘 ERROR 0.
- **참고**: 배포 전부터 대기 중이던 배치(heymanerp #4 등)는 발송 시각이 비어 뱃지가 안 뜨고 버튼은 바로 눌린다. 한 번 보내면 그때부터 뱃지가 생긴다.

## 2026-10-07 — 금액칸 +/− ×1000 단축키 폐지 + 정산 제출 모달 「기타 조정」 음수 `49381ed7` (3사 동시)

- **내용**: `app.js` keydown 가로채기 제거(+/− 는 일반 키). 포매터는 `data-money-signed` 칸만 맨 앞 `-` 유지(기본은 숫자만, §8 #58) — 정산관리 제출 모달 기타 조정 금액칸에 적용(저장부는 원래 음수 수신). 가이드 「+ 누르면 000」 2곳 삭제·RETIRED_TERMS. 가드 `MoneyInputSignTest`. cherry-pick 1(`197a2a15`).
- **검증**: deploy 런 `37581636229` 잡 5개 success(15:28→15:34 KST) · 3사 sha `49381ed7`. 로컬 전체 3,206건 중 실패 = GD 7 + 병렬 뷰캐시 rename 오류 6(순차 재실행 30건 전부 통과).

## 2026-10-08 — 여러 탭 동기화 (다른 탭이 저장하면 즉시 반영, 입력 중이면 배너) `9e73d73b` (3사 동시)

- **내용**: 서버 `rendered()` 훅이 「이번 요청에 DB 쓰기」(섬 렌더 `DB::listen` 플래그)면 `vehicles-changed` 발행 → `app.js` BroadcastChannel `car-erp-vehicles` 로 같은 브라우저 다른 탭 → `Livewire.dispatch` → 차량관리(지문 대조: 안 건드렸으면 조용히 재오픈 / `formDirty` 면 배너+저장 차단+[최신으로 다시 열기])·재고관리(재렌더). visibilitychange 1회 대조. 하트비트(30초)에도 지문 대조 → 다른 사용자 저장 30초 내. 「옛 폼 저장 거부」 가드 그대로. lang ko/en `vehicle.remote.*`. 가드 `VehicleTabSyncTest` 6(깨뜨리기 4종 확인). cherry-pick 1(`13316ab3`). SKILLS §8 #113.
- **검증**: deploy 런 `37720430255` 잡 5개 success(11:57→12:04 KST) · 3사 sha `9e73d73b` · 3사 빌드 JS 에 `car-erp-vehicles` 존재 · login 200 ×3. 로컬 전체 3,212건 중 실패 = GD 7 만.
- ⚠️ **브라우저 2탭 실측은 배포 시점에 미실시** — jin 또는 다음 세션이 확인: 탭1 패널에서 칸 하나 입력 → 탭2에서 같은 차량 저장 → 탭1 에 파란 배너·저장 차단·[최신으로 다시 열기]. 안 건드린 탭은 토스트와 함께 조용히 재오픈. 열린 탭은 `Ctrl+Shift+R` 필요(JS 변경).

## 2026-10-11 — 월정산 v3 `e5ff8165` (3사 동시, 코드 커밋 15개 cherry-pick)

- **내용**: 사내직원관리(구 영업담당자·급여 항목 월별 18항목·검차직원·관리 이상+재무) · 결재 직급(부장/전무/대표) · 업무관리자 바로 생성 버그 · 계산 단일 출처 `PersonPayoutBreakdown`/`BatchPayoutBreakdown` · 사람 카드 3화면(월정산·폰 승인·정산관리) · 결재선(steps 모드, 배치 단위) · 결재 중 인센티브 수정+변경 이력+박제 · 대시보드 급여 반영·지분율·배율·앵커 · 「월배치」→「월정산」(알림톡 승인 문구 3종 제외) · `payroll:clear-legacy-base-salary`. 마이그 5개(`2026_10_09_00000[1-5]`).
  cherry-pick: `fe0fd0bf f2608c85 dc547af9 f03d0214 6dd82a3a aef29bc2 a3766d50 d61a62ab(NotionGuideAudienceTest 는 master 에 없어 삭제 유지) 5125ac2e ebc0b16e 3586a0ad 1aeb18fe 6bbd362d 54b865f2 e102d190`.
- **검증**: deploy 런 `38111890886` 잡 5개 success(13:32→13:38 KST) · 3사 sha `e5ff8165` · 마이그 5개 Ran ×3 · login 200 ×3. 로컬 전체 3,258건 중 실패 = GD 7(+병렬 뷰캐시 flake 2건, 순차 재실행 통과).
- **배포 뒤 상태**: ssancarerp 9월 월정산 #5 = 승인 대기(종전 사다리, steps 없음) → 새 카드로 그대로 보임. `payroll:clear-legacy-base-salary` dry-run = ssancarerp 21명(구 기본급 보유) · heyman 0 · karaba 0 — **`--apply` 는 jin 지시 대기**(v3 카드는 그 칸을 안 읽는다).
- **다음**: 재무 10월 급여 입력(사내직원관리 → 귀속월 2026-10) · 사용자관리에서 부장/전무/대표 직급 지정(지정해야 결재선 모드) · Notion 가이드 발행(Codex, `--verify`).

## 2026-10-12 — 포털 `/files` 에 B/L 실물 `bill_of_lading` 추가 `4fa594c7` (3사 동시)

- dev `ddf87f55` 1커밋 cherry-pick. jin 이 ssancar 세션에서 «통관SET·수출신고서·선적사진·B/L 열자» → 앞 3종은 이미 열려 있어 실변경 = B/L 서명 URL 키 하나. 게이트·목록 응답 무변경, 마이그 없음.
- 배포 전 로컬 전체(`--parallel`) = 알려진 GD 7 실패 + **오류 4(AdminDashboard* — 병렬 워커의 Livewire 컴파일 캐시 rename 충돌, Windows 파일 잠금)**. 같은 4파일 순차 재실행 35 pass → 코드 무관.
- deploy 런 38198202087 잡 5개 success. ssancarerp 서버 `git log -1` = `4fa594c7`, `/login` 200.
- 순서 = **ERP 먼저 → ssancar**(키 없으면 포털 B/L Open 502). ssancar 쪽 4파일 배포는 jin 지시 때. 정본 = `ERP_연동_통합정리_v1.19.md` §24(ssancar 작성).

## 2026-10-12 — 포털 서류함 `has_*` 플래그 = 저장 경로형 값만 `f9ed75fe` (3사 동시)

- dev `797ac2ba` 1커밋 cherry-pick. 같은 날 `4fa594c7` 배포 뒤 ssancar 운영 확인에서 heymanerp 차량 19 「B/L Issued·Open → 502」 → 실측: `bl_document` filled 186 중 **76 이 B/L 번호 문자열**(2026-06 적재분이 번호를 문서 칸에 넣음), 서류함 열린 차 70대.
- 고침 = `Vehicle::storedDocumentPath($column)`(슬래시 포함 값만 경로) 하나를 목록 `has_bl/export/deregistration` + `/files` 가 같이 쓴다. 🚫 데이터 무변경(`bl_document` = v4 cascade 거래완료 근거). jin 결정(ssancar 세션 경유 → 이 세션에서 재확인): 적재분 재업로드 안 함, 앞으로 진행되는 차만 다운로드.
- 배포 전 3사 실측: 슬래시 없는 값 = heymanerp B/L 76 뿐(export·deregistration 3사 0, ssancar·karaba B/L 0). 로컬 전체 = GD 7 + Livewire 컴파일 캐시 rename 경합 1(순차 재실행 pass).
- deploy 런 38201606521 잡 5개 success. heymanerp 서버 `f9ed75f`, `/login` 200. 포털 반영은 다음 미러 적재(6h) — ssancar 세션이 vehicle 19 「Preparing」 확인 예정.

## 2026-10-12 — 사내직원 월정산 카드 단순화 + 이익배수 + 차량별 정렬 표 `c73aeb42` (3사 동시, 코드 커밋 10개 cherry-pick)

- dev `66c0722e`·`c360d66b`·`2fd15c84`·`a3520a02`·`8da92845`·`fe64ca1e`·`a9e7f2b6`·`2e3c8c67`·`ac7d87af`·`6dc0ed40` → master `c5eacc76`~`c73aeb42`. cherry-pick 중 dev 전용 파일(`scripts/notion-*`·`NotionGuideAudienceTest`) modify/delete 충돌 3회 → 삭제 유지로 해소.
- 내용: 사내직원 카드 = 접힌 줄 「총마진 / 실지급액 / 회사이익 / 마진율 / 이익배수」 · 펼침 왼쪽 「총마진 − 실지급액 = 회사이익」(총마진·회사이익·실지급액 초록, 음수 빨강) + 이익배수·지분율 · 이익배수 = 인센티브 전 회사이익 ÷ (급여+정산금)(`PersonPayoutBreakdown::profitMultiple`, 대시보드·정산관리 칩 공유) · 차량별 보기 = 머리글 정렬 표(순수 JS) · 폰 승인 하단 회사이익 = 급여 차감 후. 마이그 없음.
- 배포 전 로컬 전체 = GD 7 실패만. deploy 런 38208596892 잡 5개 success. heymanerp 서버 `c73aeb4`, 빌드 CSS 2개, `/login` 200.
- 옛 박제(승인·지급 완료 배치)는 새 키 없이 카드가 되살림 — 운영 heymanerp #4(10-07 승인) 그대로 표시됨(로컬 확인은 그 박제를 복사해 했다).
- 미배포 앱코드 = `NotifySend.php`(`93e5099d`) 1건 그대로.

## 2026-10-12 — 프리랜서 「회사 기여」 → 「회사이익」 명칭 통일 `bdb121d3` (3사 동시, 라벨만)

- dev `14d17bc3` cherry-pick(lang ko/en 2파일 · 가이드 소스는 dev 전용이라 충돌 → 삭제 유지). 전체 테스트 GD 7 외 실패 0. deploy 런 38211222969 잡 5개 success. ssancarerp 서버 `bdb121d3`, `/login` 200.
- 관리자 대시보드 「인원별 회사기여」 표 제목은 그대로(월정산 화면 밖 — jin 원하면 추가).

## 2026-10-12 — 양도증명서 「직인2」·「도장」 + jin 수정 양식 `436c5679` (3사 동시, 코드 2커밋)

- dev `f539553e`(기능·양식·슬롯·테스트) + `4817bf58`(phpunit `COMPANY_TEMPLATE_SET=system`) cherry-pick → master `3c4b09de`·`436c5679`. `cards.json` modify/delete 충돌 1회 → 삭제 유지. 마이그 없음.
- 전체 테스트 **3,263 / 0 실패**(옛 「GD 7」 오진 해소 뒤 첫 배포). deploy 런 38214665244 잡 5개 success. karabaerp 서버 `436c567`, 양식 md5 `6b544c7a…` = 로컬 일치, `/login` 200.
- jin 결정 A: 폴백 없음 — 직인2·도장을 올린 회사만 양도증명서에 찍힌다. **배포 뒤 할 일**: ①heymanerp super 가 기능설정 → 도장·서명에 Downloads 의 `직인2_헤이맨_명판.png`·`도장_헤이맨_원형.png` 업로드 ②karabaerp 도 올리기 전까지 양도증명서 도장 0(최근 30일 1건) ③ssancarerp 는 사용 0.
- 양식 변경: 당사자 칸 값 J/AB 부터(매핑 J5·J7·AB5~7) · 조항 21~30행 높이 · 여백 위 0.39/아래 0. 옛 `stamp_pos_*_transfer_certificate_dealer_seal/assignee_seal` 설정은 고아(무해).

## 2026-10-12 — `notify:send` 배포 `cdc9857c` + 야간 조사 텔레그램 켬 (3사 동시, 코드 1커밋)

- dev `93e5099d`(2026-09-28 작성, 10-07 보류분) cherry-pick. 전체 테스트 3,263 / 0 실패. deploy 런 38216995071 잡 5개 success. heymanerp `cdc9857` · `notify:send` 등록 확인 · 테스트 1통 「텔레그램 연결 확인」 발송(발송 OK).
- 텔레그램 켜기: 회사 PC 작업 스케줄러 인수 변경(`-SendTelegram`)은 **PC 암호 입력을 요구해 SSH 비대화형으로 불가**(schtasks /Change 가 암호를 묻고 EOF). ⇒ 스크립트에 플래그 파일 스위치(`C:\Users\SSANCAR\nightly\telegram.on` 있으면 전송) 추가(dev `08f9d221`), scp 로 PC 갱신, 플래그 파일 생성. 끄려면 그 파일 삭제.
- 매일 03:30 야간 조사 뒤 보고서가 heymanerp `notify:send` 경유로 jin 텔레그램에 1통 온다(이상 없는 날도 1통). 미배포 앱코드 = **0건**.

## 2026-10-22 — 바이어별 정산 방식 기본/5:5/7:3 `1f82f7e5` (dev `692edba8`)

- jin 「바이어 정산 방식 배포해줘」(점심 무렵). 런 39709766856 잡 5개 success, 3사 HEAD `1f82f7e5` 실측, `/login` 200×3, 마이그 `2026_10_21_000002`(buyers.settlement_ratio_pct · settlements.ratio_source) 3사 Ran.
- 배포 직후 3사 `sudo -u www-data php artisan view:clear` + `chmod -R g+rwX storage/framework/views` → 5분 관찰 신규 오류 0.
- ⚠️ karabaerp 배포 창(11:14:47)에 Livewire `islands` Permission denied **1건** — 10-21 과 같은 패턴(배포 때마다 1건씩 재발). 근본 해결(deploy.yml 캐시 단계 www-data) jin 판단 대기.

## 2026-10-21(3차) — 「제출 뒤 바뀐 정산」 월정산 탭 전용 + 문구 `222f9ebd` (dev `28cdaafc`·`d1c70734`)

- jin 「배포해줘」. 런 39553278528 잡 5개 success, `/login` 200×3. 대표 승인 링크(더미 #7)에서 상자·차량 줄 표시 빠진 것 실측.
- ⚠️ **Livewire 화면 캐시 권한 꼬임** — 2차 배포 뒤 heymanerp 14:51~14:52 차량관리 오류 11건(`scripts/18acfc0c.js` 없음), 3차 배포 중 15:10:54 1건(`islands` Permission denied).
  원인 = 배포(ubuntu)의 `view:cache` ↔ 웹서버(www-data)가 만든 캐시 폴더가 그룹 쓰기 없음(`drwxr-sr-x`). 복구 = `sudo -u www-data php artisan view:clear` + `sudo chmod -R g+rwX storage/framework/views`(3사). 배포 뒤 5분 관찰 오류 0.
  근본 해결(deploy.yml 캐시 단계를 www-data 로) = jin «재발하면 그때 다시 보자» — 보류.

## 2026-10-21(2차) — 월정산 빈틈 3가지 `59112d71` (dev `5930048c`·`a8adf5e4`·`6a8514b4`)

- **jin 승인**: 「좋아. 배포해줘.」(10-21 오후, 업무시간). 런 39550951824 잡 5개 success, 3사 HEAD `59112d71` 실측, `/login` 200×3. 마이그 1개(`2026_10_21_000001` — settlements.payout_submitted_krw · salesmen.pension_split_enabled · external_settlement_pays 표).
- **내용**: ① 월정산 제출 때 실지급 박제 → 결재 중 바뀐 정산 목록(월정산 화면·승인 링크) + 최종 승인 때 총액 재계산 ② 사내직원 2차 마감 때 등급 재평가 → 차액 자동 이월(8/6 이전 지급분·빈칸 건당액·재무 수기 입력은 제외) ③ 급여대장 판매수당을 사내직원 급여 합계에서 제외(대조용) · 헤이맨 정산금(송금 포함·회사이익 제외) · 퇴직연금 1/12 토글 · 급여대장 업로드 대조 열. 월결산 알림톡·관리자 대시보드 급여 합산도 같은 기준.
- **배포 전 실측(읽기 전용)**: 2차 마감 재평가로 바뀔 건 ssancarerp 0 / heymanerp 0 (heymanerp 무사백 6대는 6월 귀속·7/8 지급 = 8/6 환율 규칙 변경만으로 달라 보인 건이라 제외).
- **운영 쓰기(jin «배포뒤에 너가 켜주고 입력해줘»)**: ssancarerp 무사백(#29)·존(#28) 퇴직연금 토글 ON · 무사백 2026-09 헤이맨 정산금 2,800,000 (감사로그 = 시스템관리자). 더미 #7 박제 재계산(제출 뒤 바뀐 정산 9건 = 196다2669 20만→10만 + 이용빈 AL 8대, 감사로그 `dummy_resnap`).

## 2026-10-21 — 차량관리 누적검색 「목록에 쌓기」 + 목록 합계 USD 운임비(기록용)·미수금 합 `8e8d86e3`

- master `451f7c3a`·`8e8d86e3` (dev `f96593d9`·`a0e498c7` cherry-pick). 마이그 0. 업무시간(수 10:4x) 배포 — jin 「배포해줘」.
- 누적검색: 검색할 때마다 찾은 차를 `?ids=` 에 더해 메인 목록이 누적 결과(여러 대 전부·중복 제외·1회 100대 상한). 일괄 작업 대상은 종전대로 체크. 엑셀 내보내기가 ids 미러. `?ids=` 배너 문구 공용화.
- 필터 결과 요약: 운임비 USD(기록용) 합(0이면 숨김) · 미수금 합(통화별 금액 한 줄, 남은 미수만·과입금 제외, KRW 캐시 ÷ 판매환율 SQL).
- 확인: 런 39528781824 잡 5개(tests/ci · tests/mysql-check · deploy · deploy-ssancar · deploy-karaba) 전부 success · 3사 서버 HEAD `8e8d86e3` 실측 · `/login` 200×3.

## 2026-10-20(5차) — 재무처리 판매·매입 잔금 탭: 진행상태 칸 · 줄 체크 선택 합계 · 진행상태 필터 `81700959`

- dev `33f7193f` 1커밋, 마이그 0. jin 로컬 확인 후 「배포해줘」. 잡 5 green · 3사 SHA `81700959` · /login 200 ×3. 자금이체 탭은 그대로.

## 2026-10-20(3·4차) — B/L 큐 = 통관 체크 + B/L 없음 · 모바일 계좌 카드 `0aa87a24` / board 재고 completed 분류 + 거래완료 출고일 자동 채움 `a142073e`

- `0aa87a24`(dev `46b9cad4`·`2bd55e78`): 대시보드 「B/L 업로드 필요」 = 통관 체크 + B/L 없음(차량관리 「B/L 필요」 토글과 같은 조건, 구: 반입지 + B/L 없음) · 통장 잔액 계좌표 폰 = 계좌별 카드. 잡 5 green.
  ⚠️ 이 배포는 jin 「추천대로 진행해주고」를 승인으로 해석했다 — jin 이 몰랐다(«7~9번 언제 배포된거야»). 이후 「배포해줘」 명시 때만 배포.
- 운영 쓰기(jin 요청): heymanerp 신한(원화) 계좌번호 140013275958 → 140-013-275958 · 통장잔액 스냅샷 47일 → 계좌별 잔액 141행(KRW→원화, USD·EUR→외화, 날짜별 합계 = 원본 47/47 일치, 감사로그).
- `a142073e`(dev `c3b2c4d3`): /api/internal/board/inventory completed(거래완료·운항중 아님·매입취소 아님, 출고일 무관) + shipped_out B안 · 거래완료 출고일 자동 채움(선적일 → B/L 발행일 → 거래완료된 날, 취소 제외, 훅·refreshCaches·rebuild-caches). board 테스트 완료 확인 후 ERP → board 순서(jin 「배포해줘」). 잡 5 green · 3사 SHA · /login 200.
- 운영 쓰기: 출고일 보정 5대(감사로그) — heymanerp 3대 10-15 · ssancarerp 161나3012 10-08 · karabaerp 250무6014 10-01. 확정 heymanerp completed 246 · shipped_out 13. board 세션에 전달.

## 2026-10-20(2차) — 진행상태 4단계 재정의 · 「수출」 탭 합본 · 흐름도 앵커 · 입금 게이트 안내 실제 % · 「수출 진입」 명칭 · 수출통관 메뉴 제거 `0fa10f40` (3사 동시, 코드 5커밋, 마이그 0) + 3사 캐시 재계산

- `808d01f0` 진행상태: 선적중=반입지|신고서 · 선적완료=선적일 · 통관중=선적일+ETA · 통관완료=체크(선적일·ETA 는 반입지|신고서 있을 때만) · 단계 뜻 호버 · 옛 뜻 문구 정리
- `86df86e3`·`b324c1a5` 차량 편집 「선적」+「수출통관」 → 「수출」 탭(원래 탭 모양, 칸 순서만 입력 순서) · 저장 확인 모달 B/L·수출 수정 · 체크↔서류 모달 한 방향 · 옛 차 컨사이니 선택 가능
- `2c660193` 흐름도 칸 앵커(매입·말소·판매·입금·선적·통관·B/L) · 게이트 안내 박스 = 저장 게이트와 같은 기준(구: 0.5 고정) · 「통관·선적 진입」→「수출 진입」 · 「수출통관 완료」→「통관 완료」
- `0fa10f40` 사이드바 「수출통관」 메뉴·배지 제거(옛 URL 은 계속 열림)
- 로컬 병렬 전체 3,419 통과 · deploy 런 39384593851 잡 5 success · 3사 SHA `0fa10f40` · `/login` 200 ×3
- 운영 쓰기(jin 「배포해줘」 범위): `vehicles:rebuild-caches` 3사 — ssancarerp 5,370건(선적중 83→157 · 통관중 75→3 · 선적완료 3→1 · 판매중 155→159) · heymanerp 355건(통관중 16→선적중) · karabaerp 277건(변화 없음). ssancar.com 세션에 전후 대수 전달.
- dev-only 제외 = docs(notion)·CLAUDE.md·SKILLS 커밋 4개. Notion 반영 = Codex 야간 발행.

## 2026-10-20 — 알림톡 로그 사유 = BizM 결과코드+뜻 · 서류 일괄 업로드 수출신고서 통관 체크 기본 OFF `8b8367c3` (3사 동시, 코드 2커밋, 마이그 0)

- `7fcf647e`(dev `6626111a`) 알림톡 로그 「사유」 칸 = `App\Support\BizmResultCodes`(공식 코드표 232개) — 발송 거부 · 미도달(K) · 대체문자(M). super 전용 화면.
- `8b8367c3`(dev `563f6e55`) 차량관리 서류 일괄 업로드: 수출신고서는 「통관 체크 함께 켬」 기본 OFF, 말소증은 그대로 ON.
- 로컬 병렬 전체 3,407 통과·1 skip · deploy 런 39369339179 잡 5개 success · 3사 서버 SHA `8b8367c3` 실측 · `/login` 200 ×3.
- dev-only 제외 = `0aeccc4b`(Notion 카드 문구) · docs 커밋.

## 2026-10-19(2차) — 신규 등록 적립금·등록값 감사 · 말소완료 넓힘 · 정렬 겹치기 · 선적/통관/B·L 필요 토글 `e0a9cd49` (3사 동시, 코드 7커밋, 마이그 0) + ssancarerp 데이터 보정 2건

- **jin «배포하면서 너가 진행해줘»** (10-19 오후, 업무시간).
- dev `47a6e7a1`·`cd8eeb15`·`2fab0f85`·`e2a9813f`·`39b58e86`·`642397b6`·`31b6936a` → master `ebf45604`…`e0a9cd49`. cherry-pick 때 `scripts/notion-cards/cards.json`·`scripts/notion-guide-publish.php`(master 미추적) 는 빼고 커밋.
- 배포 전 전체 병렬 3,401 pass · 실패 0. deploy 런 `39206742010` 잡 5개 success, headSha = `e0a9cd49` 대조. 서버 SHA 3사 `e0a9cd49` 실측 · `/login` 3사 200.
- 내용
  - 신규 등록 때 넣은 적립금 사용 → 원장 USED·채권 회수이력 미러 기록(구: insert 라 `wasChanged` false → 차량에만 남음. 61거7486 제보). `Vehicle::created` 훅.
  - 등록 때 넣은 감사 대상 값(판매가·환율·바이어·적립금 사용 등, 0·빈 값·진행상태 제외)을 `action=created` 로 기록.
  - 차량관리 「말소완료」 = 캐시 말소완료 + 말소일 있는 차(거래완료 제외) · 엑셀 내보내기도 화면과 같은 스코프(구: 캐시 직접 — 매입중 확대도 안 따라옴).
  - 매입취소 차는 「정산 생성 필요」「운임 확정 대기」에서 제외(정산을 안 만드는 차).
  - 헤더 정렬 = 기본으로 겹침(▲ → ▼ → 빠짐, 「정렬 해제」).
  - 「선적필요」(반입지·선적일) · 「통관필요」(통관 체크·신고서) · 「B/L필요」(통관완료 조건 충족 + B/L 없음) 토글. 단일 출처 `Vehicle::scopeStageGap`. ssancarerp 배포 전 실측 634 / 453 / 854.
- **운영 쓰기 (ssancarerp, jin 승인, dry-run 후 apply, 스크립트 = 세션 스크래치 `fix_1019.php`)**
  - 적립금 7대(8행): 149주9197 50 · 37마2807 2,550(등록 2,550 → 842 로 줄이며 REFUND 1,708 만 남았던 차) · 11구4200 9,965 · 56노3453 10,500 · 399수7204 1,300 · 32도7174 150 · 135라6262 200 · 61거7486 200 EUR. 각각 SavingsStatus USED + ReceivableHistory(savings, 미러 플래그로 savings_used 재가산 없음). 바이어 잔액: GOLDEN AUTO 26,992 → 3,977 · **AUTO ANDI 0 → −1,300**(이미 다른 데 쓴 것으로 보임 — 실무 확인 필요) · Flo 200 → 0 등. 미수·savings_used 무변경. 검증 = 3사 원장 불일치 0.
  - 엑셀 적재(v5) 선적일 있고 출고일 없는 25대: 출고일 = 선적일 → 23대 거래완료, 156두7615·379우9212 는 미수가 있어 통관완료 유지.
- **추가 운영 쓰기 (jin «채워 넣어주라. 정합성 한번 확인»)**: 채권 회수이력 적립금(savings) 미러 소급 — ssancarerp 354줄(08-28/29 적재분, 날짜 = 원장 USED 날짜) · heymanerp 2줄(07-28 미러 도입 전) + 상쇄 2줄(ssancarerp 316도2502 +1,350 = 09-07 바이어 미지정 상태 입력분 · heymanerp 96더5119 +73,550 = 07-24 사용분). `$skipSavingsSync` 로 savings_used 재가산 없음, 로그인 없는 실행이라 정산 자동 생성 없음.
  - 점검(3사, 쓰기 후): 판매탭 = 회수이력 불일치 **0** · 판매탭 = 바이어 원장 불일치 0(예외 1 = 316도2502 — 바이어 탭에서 차량 없이 CANCELLED −1,350 으로 수동 정정한 건이라 차량 단위 원장만 −1,350, 바이어 잔액은 맞음) · 채운 차 미수 캐시 변화 0 · 바이어 잔액 = 거래 합 불일치 0.
  - 잔액 음수(ssancarerp, 실무 확인): ALTRIM −250 · WPR GmbH −19,692(둘 다 08-28 적재 — 엑셀에 적립 없이 사용만) · AUTO ANDI −1,300(위 보정).
- Notion 재발행(Codex) — 정렬·말소완료·토글 카드.

- **추가 (같은 날, jin «wpr은 진행해줘. 적립금은 환율 필요없지. 잔액이 10,099가 맞아»)** — ssancarerp WPR GmbH(buyer#223) 적립금 USD→EUR 1:1 이체, ADJUSTMENT 2행(USD −29,791 · EUR +29,791). 원인 = 엑셀은 적립금을 통화 구분 없이 써서 EUR 차 9대 사용분이 USD 적립(30모4989 46,793)에서 나갔다. 결과 USD 0 · EUR 10,099(거래 합 = 최신잔액 ✅). 차량·미수·정산 무변경. ALTRIM −250 은 그대로(jin «추후 확인» — 2025 적립이 적재 안 된 것으로 보임).
- **AUTO ANDI −1,300 종결** — jin: 적립 1,300 을 안 넣어서 생긴 일이라 실무에서 적립을 기입함(코드·스크립트 조치 없음).

## 2026-10-19 — 알림톡 점검 후속 · 사내직원 급여 「지급합계 ₩0」 `f6a03834` (3사 동시, 코드 2커밋, 마이그 0)

- **jin 「배포해줘」** (10-19 오전, 업무시간 — artisan down 1~3분 감수).
- dev → master: `1db1f645` → `ddfe1b49` · `11886a96` → `f6a03834`. `.md`·dev 전용 파일 없음(충돌 0).
- 배포 전 전체 병렬 3,389 pass · 실패 0. deploy 런 `39193657392` 잡 5개(`tests / ci`·`tests / mysql-check`·`deploy`·`deploy-ssancar`·`deploy-karaba`) 전부 success, headSha = `f6a03834` 대조.
- 서버 SHA 실측(읽기 `git log -1` 단독) 3사 `f6a03834` · `/login` 3사 200.
- 내용
  - 꺼진 알림톡은 대상 수집·「건너뜀」 기록을 안 한다(매일 명령 11개 + 보증금 독촉 2종 + 정산 생성 훅). 배포 전 ssancarerp 30일 로그 23,476행 중 skipped 21,821행(93%).
  - 선적 임박 [N%미만] = 운영 설정·바이어 재정의(3사 설정 60%). 본문 끝 안내문 「[50%미만]」은 승인 문구라 다음 재등록 때 변수로.
  - 월결산 지급총액 = 실지급 + 급여 + 조정. 예치금 반환은 회사이익에서 안 뺀다(10-15 규칙 위반 수정).
  - `erp_dealer_balance_due` 삭제 · 자금보고 말일 18:00 폐지(월 09:00 만) · 안내 화면 발송 시점 설명 3건.
  - 사내직원관리 급여 패널 「지급합계」 = `$wire` 상태로 계산(구: 입력칸 DOM 을 @input 때만 → 패널 열기·월 변경 시 ₩0). 실사례 ssancarerp 굴러자 2026-09 = 2,740,000.
- 배포 뒤 할 일: jin 이 굴러자 9월 패널에서 ₩2,740,000 확인(브라우저 실측은 로컬 8001 꺼져 있어 미실시). 다음 월결산 알림톡(10월분)부터 ssancarerp 지급총액이 급여만큼 커진다.

## 2026-10-17 — 업무 대시보드 역할 뷰 5개 · 관리자 대시보드 리드 2카드/탭 기준일 · 사이드바 스크롤바 `e41e2679` (3사 동시, 코드 6커밋, 마이그 0)

- dev `d48b7ef2`(사이드바 스크롤바 CSS) · `e67b5046`(업무 대시보드 역할 뷰 5개) · `0a7f606c`+`e61ba06a`(관리자 대시보드 리드 2카드·탭 기준일·캐시 salt) · `8683adc3`(카드 접힘·멈춘 차 15대씩) · `18460388`(멈춘 곳 칩) → master `0b208760`…`e41e2679`. cherry-pick 때 `CLAUDE.md`·`scripts/notion-cards/cards.json`·`docs/design/mock/*.html`·`tests/Feature/NotionGuideAudienceTest.php`(전부 master 미추적) 는 빼고 커밋(modify/delete 충돌 = 삭제로 해소).
- deploy 런 `39016108157` 잡 5개 success. 서버 SHA 3사 `e41e2679` 실측. 전체 테스트 로컬 3,382 통과(1 skip). 가이드 `--verify`: 부서 가이드·워크플로우 정합, 카드 3장 불일치(업무·일반사용자·관리자 대시보드 — Codex 재발행 대상).
- 배포 뒤 할 일: ssancarerp 자금보고 토글 ON(jin) · Notion 카드 재발행(Codex) · 🚫 karabaerp 자금보고 토글 켜지 말 것.
- 🚨 **사고(내 실수)**: 배포 확인용 SSH 명령에 `php artisan down` 이 섞여 들어가 **3사 약 1분(17:1x KST) 503**. 503 을 보고 즉시 `php artisan up`, 3사 200 복귀. 데이터 무영향. 교훈 = SKILLS §8 #119.

## 2026-10-16(4차) — 진행상태 v4 4단계 조건 재정의 `40888fe8` (3사 동시, 코드 1커밋, 마이그 0)

- jin «선적중→선적완료→통관중→통관완료 조건을 다시 볼까 해». 실측 3사 분포로 「통관완료 0대(도달 불가)·통관중 몰림(ssancarerp 858)」을 드러내고, 보유 필드 조합별 재분류 매트릭스로 결정. (가)안 = 선적중=반입지 · 선적완료=반입지+선적일(신고서 무관) · 통관중=수출신고서 · 통관완료=통관 체크 · 거래완료=B/L. 출항 이후는 운항 뱃지(ETA 당일부터 도착예정). 차량관리 pill 에서 v3 라벨(수출통관중/완료) 제거(3사 캐시 0대). next_action 라벨 ko/en 갱신. SKILLS §8 #118.
- dev `eb9673fc` → master `40888fe8`. 로컬 병렬 전체 3,368 pass · 실패 0(구 규칙 기대 테스트 9파일 갱신 + ProgressRuleV4StagesTest 5). deploy 런 38898180314 잡 5개 success. 3사 SHA `40888fe8`, Pending 0, /login 200. 운영 쓰기 없음.
- **배포 뒤**: 캐시 컬럼이라 05:00 `vehicles:rebuild-caches` 뒤 반영 — 예상 이동 ssancarerp 통관중→통관완료 858·선적완료→통관중 52 / heymanerp 47·2(+판매단계 21대가 통관중·완료로) / karaba 149. ssancar.com 세션에 통지(htdocs-b9, 19:xx) → 그쪽 할 일 2건 = 포털 레일 7/8/9 재번호(선적완료 7·통관중 8·통관완료 9) → ✅ 같은 날 밤 ssancar.com 배포 완료(`portal_mirror.php`·`portal_data.php`, 05:00 전) · `pm_row` 에 cancel_status 노출+표시 규칙(진행상태 칩+취소 칩 나란히 제안 예정) — jin 답 대기. Notion 재발행(Codex): 「진행상태 10단계」 카드.
- 곁다리: jin 이 ssancarerp 60두1818 [마감 취소] 실행 확인(closed 4→3).

## 2026-10-16(3차) — 매입취소: 취소완료=거래완료 · [마감 취소] · 마감 버튼 완납 시 숨김 · 사내직원 마감 즉시 정산됨 `f84bc87e` (3사 동시, 코드 2커밋, 마이그 0)

- jin 제보(ssancarerp 60두1818 «완납인데 미수마감을 눌러버렸다»): 감사로그 실측 = 09-18 00:06:27 취소 전환 → 00:06:32 미수 마감(잔금 0건 → 손실 500,003 동결) → 00:07:59 잔금 입력. **설계대로 동작, 순서가 거꾸로**(실무자가 기억한 「안 눌린다」는 입금이 먼저일 때만 뜨는 가드). SKILLS §8 #117.
- Vehicle cascade: `cancel_status=cancelled` + `sale_price>0` + 미수 0 → **거래완료**(위약금 없는 취소 차·미수마감 차 제외). 돈 큐($activeOnly 중 purchase_unpaid·sale_unpaid·purchase_balance_due·exchange_rate_missing)는 취소 차를 진행상태 무관하게 남김(실측 영향 0대). 목록은 「거래완료」+「취소완료」 뱃지 둘(종전 렌더 그대로, 가드 추가).
- 차량 패널: [미수 마감] 은 미수>0 일 때만 · **[마감 취소]** = cancelled_closed + 미수 0 + `cancel_loss_settled_at` NULL → cancelled(취소완료) + 손실 NULL + 감사 `purchase_cancel_reopened`. 사내직원 마감은 프리랜서 몫 0 이라 `settlementStage()` 즉시 done(영구 「정산대기」 해소). 감사 액션 사전 2개 추가.
- dev `fc0fa4ed`·`af128688` → master `4f22fc91`·`f84bc87e`. 로컬 병렬 전체 3,362 pass · 실패 0. deploy 런 38865329521 잡 5개 success. 3사 SHA `f84bc87e`, Pending 0, /login 200. 운영 쓰기 없음(스크립트 정정은 분류기 차단 → 화면 버튼으로).
- **배포 뒤 할 일**: ① jin/관리 이상이 ssancarerp 60두1818 매입 탭 [마감 취소] 클릭(그 저장으로 거래완료). ② 진행상태 캐시는 05:00 `vehicles:rebuild-caches` 가 돌린다 — 예상 이동 ssancarerp 10(+60두1818 1)·heymanerp 1·karaba 0. ③ Notion 재발행(Codex): 관리 가이드 매입취소 절 + 카드 「매입」.

## 2026-10-16(2차) — 적립금 처리자·감사 컬럼 · 바이어 패널 표 · 과입금→회사이익 `0ad8acac` (3사 동시, 코드 4커밋, **마이그 2**)

- jin 제보(heymanerp ALKEO «적립금 추가·취소 기록이 있는데 로그엔 없고 누가 했는지 안 나오네»): `savings_statuses.created_by` + `SavingsStatus::booted`(처리자·감사 행 column=종류 키·값「EUR +280.00 → 잔액 280.00」) → 감사 화면 「컬럼」에 적립/사용/환불/취소/조정. 바이어탭 적립금 「처리자」 열, 현금 탭 처리자 글자. 기존 행은 「-」.
- 바이어 패널 표 4개 한 가족(머리줄 배경·패딩·얼룩·테두리, 580px 라 열 불변). `even:` 변형 CSS 빌드 확인.
- 과입금 → 「회사이익으로 전환」(jin «B 맞아»): 회수방법 `company_income`(버튼 전용) + **MySQL enum 마이그** + 미수 제외 미러. 관리자 대시보드 회사 순이익에 전환일 기준 KRW 로 더하고 「+ 과입금 회사이익」 줄. 잡손실은 종전대로 기록만. 월결산 알림톡·월정산 카드엔 안 들어감.
- dev `4077ae68`·`c1831bec`·`886cd95d`·`89ddcdcd` → master `6984bf30`·`fe461860`·`141b8e16`·`0ad8acac`(notion 삭제 유지). 로컬 병렬 전체 3,355 pass · 실패 0. deploy 런 잡 5개 success. 3사 SHA `0ad8acac`, 마이그 2 Ran, enum 에 company_income·savings_statuses.created_by 실측 확인, /login 200. 운영 쓰기 없음.

## 2026-10-16 — 통관 SET Ver.2 `adf8dc3a` (3사 동시, 코드 1커밋, 마이그 0, 양식 xlsx 3개)

- jin 10-15 «서류탭 통관SET 옆에 나란히 Ver.2». 원본 = heymanerp 생성본을 jin 이 손본 xlsx(Desktop/heyman/통관SET_28머2098_20261012.xlsx). 실측 차이 = ① 차량인보이스 탭 삭제 ② 차량팩킹 상단 오른쪽 블록(Reference No.·CO·ID·Remark·L/C) 제거 + 전폭 병합 + G9 그림 제거. 나머지(값·노란칸·통화서식·도장)는 생성 흔적이라 미반영.
- 양식 3사 `clearance_set_v2.xlsx` = `scripts/build-clearance-set-v2.php` 가 각 세트 Ver.1 에서 빌드(노란칸·회사정보·직인 보존). 끊긴 수식 2개(팩킹 E17·Travel F29) + Excel 자동치환 4개를 구매리스트 칸으로 고정. type `clearance_v2`(ClearanceSetV2Mapping = Ver.1 config 상속), 서류탭 카드 2열, PDF·메일 첨부, StampSlots(차량인보이스 슬롯 제외), 라벨·파일명 Ver.1/Ver.2.
- dev `7027f6f7` → master `adf8dc3a`(SKILLS·notion·karaba 파생 스크립트 삭제 유지). 로컬 병렬 전체 3,350 pass · 실패 0. deploy 런 잡 5개 success. 3사 SHA `adf8dc3a`, /login 200, 3사에서 `build-clearance-set-v2.php --verify` ✅. 운영 쓰기 없음.

## 2026-10-15(5차) — 지급 결재 결과(승인완료·반려) 알림톡 수신 확장 `fcb1114f` (3사 동시, 코드 1커밋, 마이그 0)

- jin «승인완료·반려도 최고관리자에서 역할 나누었듯이 — 체크한 역할에 알림톡» → 2번안. `erp_payout_done`·`erp_payout_rejected` 가 역할 선택형(선택지 = 결재선 전원/재무/관리, 기본 결재선 전원, 제출자 항상). 결재선 전원 = steps 승인자 ∪ 실제 서명자(`payoutNoticePhones`). 요청은 종전대로 차례 1명. 템플릿 문안 무변경(BizM 재승인 불필요).
- dev `1cbe4a1b` → master `fcb1114f`(docs·notion 삭제 유지). 로컬 병렬 전체 3,347 pass · 실패 0. deploy 런 잡 5개 success. 3사 SHA `fcb1114f`, /login 200. 운영 쓰기 없음. 알림톡 안내 화면에 체크박스가 새로 뜬다(기본값 그대로면 설정 불필요).

## 2026-10-15(4차) — 통장 마감잔액 입력 = 재무·업무관리자(+대표)만 `7fc64cc6` (3사 동시, 코드 1커밋, 마이그 0)

- jin «업무대시보드에 통장잔액 입력하는게 전부 오픈될 필요없어서 — 일반사용자 재무와 업무관리자만». `User::canEnterCashBalance()` 에서 일반사용자 [관리] 제거(관리 이상 기본값의 명시적 예외). 업무·관리자 대시보드 입력 카드와 저장 액션이 같은 게이트.
- dev `048c0704` → master `7fc64cc6`(notion 2파일 삭제 유지). 로컬 병렬 전체 3,344 중 **1 실패 = 알려진 흔들림 `BuyerAccountScreenTest::test_cash_usage_is_capped_and_pages`**(순차 재실행 34/34 통과, 변경과 무관). deploy 런 38690573748 잡 5개 success. 3사 SHA `7fc64cc6`, /login 200. jin 이 잔액 입력 중이라 보류했다가 «괜찮아» 로 진행.
- 🔧 **운영 쓰기 1건(jin)**: ssancarerp 신한 원화 계좌 #8 번호 정정 `014012305310 → 140012305310`(감사로그 1줄, 잔액 이력은 계좌 id 라 무영향).

## 2026-10-15(3차) — 퇴사 정산 예치금 반환 줄 · super 제출 가능 `e4376cce` (3사 동시, 코드 3커밋, 마이그 0)

- jin «퇴사자에 예치금이 있다면 그 예치금까지 다 포함되어서 최종금액으로» → ssancarerp 실측 이승훈(#22, 10-15 퇴사, 예치금 1,000만, 확정 3건 합 19,153). 모달이 보유액 전액을 「예치금 반환」 줄(`kind=deposit`)로 선입력(지우거나 줄일 수 있음), 지급 총액·알림톡 총액엔 포함, 회사이익 3곳(profitStats·사람 카드·관리자 대시보드)에선 제외, **최종 승인 때 `salesmen.deposit_krw` 차감 + 감사로그**(반려 무변경).
- jin «시스템관리자도 버튼 보이게» → `canSubmitPayoutBatch()` 에 super 추가(재촉 [재전송]은 종전대로 제외).
- 가드 테스트 1건 추가(직원은 그 달 급여 항목이 있어야 월정산에 오른다 — jin 확인 요청에 대한 답).
- dev `16f0f69c`·`bebd04aa`·`156e098d` → master `6a3843cc`·`5456e05b`·`e4376cce`(docs·notion 삭제 유지). 로컬 병렬 전체 **3,343 pass · 실패 0**. deploy 런 38685480654 잡 5개 success. 3사 SHA `e4376cce`, Pending 0, /login 200.
- 🔧 **배포 뒤 운영 쓰기 2건(jin «배포하면서 넣어줘»·«황진영은 지워줬으면»)**:
  - heymanerp 테스트 계정 **황진영(#10) 삭제** — 6월 승인 배치 #1(2,770,750원) 제출자 10→6(이새롬)·조정 #1 작성자 이관 뒤 하드 삭제(감사로그 3줄). 소프트삭제된 담당자 행 #5 는 계정 연결만 끊김.
  - **직원 명부 백필 `salesmen:sync-staff --apply`** — ssancarerp 7명(김다정·김희연·박수정·유재숙·이솔·이정아·최현방, 관리→직원) · heymanerp 1명(이다은) · karabaerp 0. 재실행 dry-run 0명.

## 2026-10-15(2차) — 자금보고 알림톡 손익 아이템 줄(BizM 재등록본 승인 뒤) `373e9d95` (3사 동시, 코드 2커밋, 마이그 0)

- jin «자금보고 알림톡 승인 났는데 배포해도 될 것 같은데» → «KARABA 제외 2사만 변경». 순서 = BizM 승인 → 코드 배포(10-13 메모 그대로).
- dev `d22a9a36`+`8b45da57` → master `8236f7af`·`373e9d95`. 변경 4파일(`AlimtalkCapitalWeekly`·`AlimtalkTemplates`·재등록 xlsx 스크립트·`CapitalStatusTest`).
- 토글 실측(배포 전): heymanerp 켜짐(신 등록본) · ssancarerp 꺼짐(신 등록본, jin 이 켜면 발송) · **karabaerp 꺼짐(구 등록본 — 켜지 말 것, 켜면 K140류 반려)**.
- deploy 런 38674820089 잡 5개 success. 3사 SHA `373e9d95`, /login 200.

## 2026-10-15 — 퇴사자 정산 · 판매탭 적립금 1회성 · 「입금 외 정리」 줄 · 일괄 서류 업로드 체크 함께 켬 `fb72563a` (3사 동시, 코드 11커밋, **마이그 2**)

- jin 결정(10-15): 퇴사일은 **사내직원관리**(`salesmen.left_at`) · **프리랜서만** 즉시 정산 배치(`settlement_payout_batches.kind=leaver`+`salesman_id`, 달 안 닫음, 미확정·미수 보류 있으면 제출 불가, 일반 목록·일괄확정에서 제외, 퇴사자 표 안에서 확정·예외) · 사내직원은 월정산 그대로(비활성이어도 급여 줄) · 알림톡은 `erp_payout_request` 「제출」 칸 변수로만 · 승계·예치금·로그인은 수동.
- 적립금(41소7691 제보 — 판매탭 칸만 누적 편집칸): 「이번에 쓸 금액」 1회성 + 바이어×통화 잔액 초과 거부 + 잔금 위 「입금 외 정리」 색 뱃지 줄(적립금 보라·기타 노랑·합계 초록). 이력·되돌리기는 판매탭에 안 둔다(바이어 적립금 탭).
- 일괄 서류 업로드(말소증·수출신고서): 「체크박스도 함께 켬」 옵션(기본 ON) — 파일과 같은 `update()` 배열에 플래그 → 단건과 같은 훅.
- dev `b2dcb962`~`c4cd0c94` → master `6cb0c724`~`fb72563a`(docs·notion 삭제 유지). 로컬 병렬 전체 **3,341 pass · 실패 0**(HEAD). deploy 런 38673925041 잡 5개 success. 3사 SHA `fb72563a`, 마이그 2 Ran, /login 200.
- 🔧 **배포 뒤 운영 쓰기 2건(jin 승인)**:
  - heymanerp **17대 거래완료 소급** — B/L 파일 없이 출고·완납·정산 끝난 차(id 91·92·95·123·129·132·133·144·148·151·153·164·165·166·176·180·184)에 `progress_status_rule_version=5`(08-27 소급 전용 규칙) + 캐시 갱신 + 감사로그 `progress_rule_v5_backfill`. 결과 17/17 거래완료, 도착완료∧비거래완료∧B/L없음 **0대**. 정산 신규 생성 0.
  - 3사 **서류 체크 백필**(서류 있음+짝 체크 없음 → 체크 ON, 모델 save 로 cascade·감사, 감사로그 `bulk_document_flag_backfill`): ssancarerp 수출신고서 **290**(진행상태 선적완료→통관중 **263**) · heymanerp 수출신고서 **179**(→통관중 **54**) · karabaerp 말소증 1(변화 0). 바뀐 차 = 전부 「반입지+수출신고서+거래완료 아님」 — 규칙상 한 단계 앞.
- 교훈: 병렬 로그는 `⨯` 를 안 찍는다 — 판정은 `Failures:`/`exit=` 줄(2차 전체에서 1건을 놓친 채 푸시했다가 다음 커밋으로 고침). 백그라운드 테스트 래퍼에 `tail` 을 붙이면 셸이 안 끝난다(20분 잔존).

## 2026-10-14(밤 3) — FOB + 「FOB포워더」 + 완납 → 거래완료 · 병렬 테스트 rename 충돌 해결 `696a85d6` (3사 동시, 코드 1커밋, **마이그 1**)

- jin «인코텀즈 FOB + 포워딩사 FOB포워더면 판매완료 = 거래완료(B/L 은 바이어가 발급)» + «배포 하나에 20분? 둘 다 적용해서 실적용».
- dev `5628ece4` → master `696a85d6`(.md·notion 삭제 유지). `forwarding_companies.buyer_handles_bl`(기존 「FOB포워더」 행 켬 — 3사 전부 플래그 1건, 차량 0대 → 배포 직후 변화 0) · 포워딩사 관리 체크박스 · `Vehicle::progress_status` v4 에 bl_document 다음 규칙 · 거래완료 진입 훅이 정산 자동 생성.
- ⚡ **배포 절차 전환**: `AppServiceProvider::register` 가 `TEST_TOKEN` 별 `view.compiled` 분리 → 로컬 병렬 전체 **3분 45초 · 3,315 pass · rename 충돌 0**. 순차 14분 대신 이걸 게이트로 쓴다(CI 가 전체를 다시 돈다). deploy 런 38532090780 잡 5개 success(7분 11초). 배포 1회 = cherry-pick 1분 + 로컬 4분 + CI 7분 ≈ **12분**(종전 22분+).
- 효과: 실무자가 FOB 차량의 포워딩사를 「FOB포워더」로 고르면 완납 시점에 거래완료 + 정산 생성. 포워딩사 관리에서 다른 회사도 체크 가능.

## 2026-10-14(밤 2) — board sync 변경 없는 requested 행 no-op `60a5a3e2` (3사 동시, 코드 1커밋, 마이그 0)

- board 세션 3번째 요청(«선언형 sync 가 기존 묶음을 그대로 실어 와도 갱신·알람 재발사·updated 집계를 하지 않게» — heymanerp 무사백 requested 35대: 새 차 1대에 알람 35건 재발사 + 「갱신 35」). jin 「배포해줘」.
- dev `f3bcd16a` → master `60a5a3e2`(docs 삭제 유지). `ShippingRequestController::sync()` requested 분기에 `sameBundleAttrs()`(null·''·숫자 표기 동일시) → 전부 같으면 continue. 응답 모양 그대로, 어느 배열에도 안 셈. 문서 §5-2.
- 로컬 master 순차 전체 **3,308 pass · 실패 0**(815초). deploy 런 38528843204 잡 5개 success. 3사 SHA `60a5a3e2`, /login 200.
- 효과: 다음 board 선적요청부터. board 측 「안 묶인 차만」 화면(board dev `aa5c6cb`) 배포 순서 무관.

## 2026-10-14(밤) — board 포털 정산 행 `margin_rate`(마진율) 동봉 `fe21493d` (3사 동시, 코드 1커밋, 마이그 0)

- board 세션 요청(«정산 응답 3곳 차량 행에 margin_rate — jin 이 board 요약 화면 「차량번호·마진율·건당금액」 표 지시»). 마진 노출 = 대표 승인 사안이라 dev 에만 두고 jin 에게 되물음 → jin 「배포해줘」.
- dev `0545749b` → master `fe21493d`(docs 는 삭제 유지). `/settlements` · `/payout-batches` settlements[] · unbatched_paid[] 에 `Settlement::margin_rate`(승인 카드 「차량별 보기」와 같은 값, null 그대로). 마진 raw 는 여전히 없음 — 가드 `BoardPayoutBatchApiTest::test_rows_carry_margin_rate_only_and_never_raw_margin`.
- 로컬 master 순차 전체 **3,307 pass · 실패 0**(830초). deploy 런 38526320702 잡 5개 success. 3사 SHA `fe21493d`, /login 200.
- board 는 값이 없으면 「—」(board dev `e196415`) → 배포 순서 무관, board 재배포 없이 채워진다.

## 2026-10-14(저녁) — 계좌별 잔액 정정(세 통화·− 직접 입력) · 월정산 급여 항목 줄 · board /bundles 미수 4필드 `38bc1a22` (3사 동시, 코드 4커밋, 마이그 0)

- jin 지적 두 건(«신한이라고 한화만?» · «토글로 할 필요가 있나») + «기입된 항목만 펼침에» + board 세션 요청(«/bundles 차량 행에 /shippable 의 미수 4필드») → «board 쪽이랑 같이 묶어서 배포».
- dev `b449dba5`·`3c0d9639`·`80a38b20`·`f72ddf60` → master `b3fa1869`·`3a4d1e92`·`fd353ae6`·`38bc1a22`(dev 전용 notion·docs·NotionGuideAudienceTest 는 삭제 유지).
- 로컬 master 순차 전체 **3,306 pass · 실패 0**(823초). deploy 런 38521580160 잡 5개 success. 3사 SHA `38bc1a22`, /login 200.
- 효과: 업무 대시보드 잔액 = 어느 계좌든 KRW/USD/EUR 세 칸, 원화 음수는 `-` 직접(토글 없음, 계좌 0건인 heyman·karaba 의 3칸 폼도 동일). 월정산 카드 펼침에 기입된 급여 항목만 줄. board 선적 계획의 「환율 미입력」 거짓 칩은 board 가 /bundles 를 다시 읽는 순간 사라진다(board dev `cf1cebc`·`32c5de9` 배포 순서 무관).
- 같은 날 운영 쓰기(jin 지시): ssancarerp `payroll:clear-legacy-base-salary --apply` 21명 비움(heyman·karaba 0). `salesmen:sync-staff --apply` 는 아직 승인 대기(ssancarerp 7 · heymanerp 1).

## 2026-10-14 — 매입총액 컬럼 · 전화번호 검색 · 전 컬럼 정렬 · 직원 명부 확장(검차직원 사용자관리 등록) · 급여대장 xls 업로드 · 계좌별 통장 잔액 `d17d9a22` (3사 동시, 코드 10커밋, **마이그 4**)

- jin «한번에 하면 어디서부터 어디까지?» → master `12f9e720` 이후 dev 전부에서 BizM 승인 대기 2건(`d22a9a36`·`8b45da57`)만 제외. dev→master cherry-pick 10건(`e2b07003`·`297a9003`·`6d8c0ed5`·`c4d4c66a`·`3bd85983`·`3da0c0cb`·`c702a712`·`90e8374b`·`55897eda`·`1bbbec1e`; `6cbe08a0` 은 settings.local.json 되돌림이라 빈 커밋 → skip). 충돌 = `.claude/settings.local.json`(master 판 유지) · dev 전용 `scripts/notion-*`·`docs/*`·`tests/Feature/NotionGuideAudienceTest.php`(삭제 유지).
- 마이그 4건: `salesmen.type` enum +staff · `users.email` nullable(검차직원 = 로그인 없음, unique 인덱스 유지 확인) · `salesmen.employee_no` · `cash_accounts`+`cash_account_balances`. 3사 `migrate:status` 전부 Ran(heymancar 배치 69 · karaba 78 · heysellcar 84). 라운드테이블은 컬럼·테이블 추가뿐이라 생략(jin 에게 고지).
- 로컬 master 순차 전체 **3,303 pass · 실패 0**(771초). deploy 런 38515803228 잡 5개 success. 3사 SHA `d17d9a22`, /login 200.
- 배포 뒤 운영 쓰기(jin 「SSANCARERP에 계좌등록은 너가 해줘」): ssancarerp `cash_accounts` 7건 생성(잔액계좌정보.txt — KRW 6 + 하나 외화 USD/EUR 1, 감사로그 `cash_account`). heyman·karaba 는 계좌 0 → 종전 3칸 폼.
- `salesmen:sync-staff` dry-run: **ssancarerp 7명**(김다정·김희연·박수정·유재숙·이솔·이정아·최현방, 전부 user/관리 → staff) · heymanerp 1명(이다은 user/관리) · karaba 0. **apply 는 jin 승인 대기.**
- 효과 시점: 컬럼·정렬·검색 = 즉시. 명부 탭·검차직원 역할 = 즉시(기존 관리직은 apply 뒤). 급여대장 업로드 = 실무자가 09월 파일 올릴 때(이름 다른 2명 수동 연결 1회). 계좌별 잔액 = ssancarerp 다음 입력부터 — 첫날 7개 전부 넣어야 합계가 맞다(미입력 경고 띠).

## 2026-10-13(저녁) — 알림톡 재시도·09:30 따라잡기 + ko 누수 + board 라벨 ko + 연동 판매값 감사 `12f9e720` (3사 동시, 코드 4커밋, 마이그 0)

- jin «지금 바로 올릴 건들 추려봐, BizM 만 빼고». dev `987321ea`(알림톡 ConnectionException 3회 재시도 + 일간 9종 09:30 재스케줄, `once_per_day` 코드·번호·차량 단위 중복 방지, 로그 안 남김) · `f92a482f`(lang/ko auth·pagination·passwords + ko.json + 설정/인증 화면 `__()`, 가드 2건) · `560509ef`(board 요청 알림톡 라벨 `__(…,'ko')` — 운영 heymanerp·ssancarerp `.env APP_LOCALE=en` 실측, `.env.example` ko) · `4fa56225`(AUDITED_COLUMNS sale_date·currency + 연동 생성 시 sale_price/currency/exchange_rate/sale_date/buyer_id/consignee_id 값 있는 칸만 inbound_purchase_sync 행) → master `f13a784a`·`a9d9d84d`·`8808b6d0`·`12f9e720`.
- 건너뜀: `13bbf6a8`(scripts/nightly ps1 BOM — master 에 그 폴더 없음, 회사 PC 사본은 직접 교체됨) · `d22a9a36`+`8b45da57`(자금보고 손익 아이템 줄 — **BizM 재승인 전 배포 금지**, dev 대기).
- 로컬 전체(master 조합) 3,278건: 병렬 rename 경합 7 Error → 7개 클래스 순차 59 pass, 실패 0. deploy 런 잡 5개 success. 3사 `12f9e720`, `lang/ko/pagination.php` 존재, 09:30 스케줄 반영.
- 효과 시점: 한글 누수·감사로그 = 즉시. 알림톡 재시도 = 다음 발송부터. 09:30 따라잡기 = 10-14 평일부터. board 라벨 = 다음 board 요청부터.

## 2026-10-13 — 모바일: 자금추이 스파크라인 DPR 자기증식 + 폰 줄바꿈 6곳 + 알람 카드 벨 아이콘 `62638f24` (3사 동시, 코드 4커밋, 마이그 0)

- jin «모바일에서 관리자대시보드 그래프 깨지던데». 원인 = `app.js drawCapitalTrend` 가 캔버스 자신의 clientWidth 를 재서 `width = w×dpr` 로만 키우고 CSS 크기를 안 잡아, 다음 측정이 그 값을 읽어 30초 폴링·resize 마다 배로 커짐(Playwright 실측 DPR 3: 900→2700→8100px, DPR 2: 600→1200→2400). 데스크탑 DPR 1 은 무증상. 고침 = 부모 폭 측정 + `cv.style.width/height` 고정 + canvas `block w-full`. 가드 `CapitalTrendCanvasSizingTest`(정적, 깨뜨려 확인). SKILLS §8 #116.
- 폰 390px 로 22개 화면 전수 캡처(`playwright-core` + 설치된 Chrome, 스크래치패드): main 가로 넘침 = 차량관리 하단 도구줄(459)·선적요청 액션 묶음(485) 2곳, 글자 세로 쪼개짐 = 월정산 승인줄 [반려]·정산관리 제목/[예외 대상]·회사이익 순위표·자금현황 머리줄. 전부 `flex-wrap`/`whitespace-nowrap`/`min-w-[560px]` 로, 데스크탑은 `sm:` 로 종전 유지. 도구줄 nowrap 은 컨테이너가 아니라 버튼 5개에(팝오버 상속 차단, advisor 지적). 재스캔 넘침 0.
- 통관서류 알람 고정 카드(330px) = jin A안: 폰(sm 미만)은 새 알람이 있어도 접힌 벨로 시작, 글자 없이 🔔 + 건수 배지만(jin «그냥 벨 아이콘으로»). 데스크탑 자동 펼침 그대로. 가드 `AlarmCardPhoneCollapsedTest`.
- 재무탭 「인원별 정산지급액」 빈 차트는 fullPage 캡처 도구 영향 — 탭 전환·새 진입 모두 정상(2번째 버그 아님).
- dev `3647830e`·`0c096117`·`d9339257`·`abbf5787` → master `9e5abaaa`·`ab9d9bff`·`e0a43f99`·`62638f24`(충돌 0). 로컬 전체 3,274 pass(병렬, 실패 0). deploy 런 38340231717 잡 5개 success. 3사 서버 `62638f24`, 번들 `app-BgGEadUn.js` 에 `parentElement.clientWidth` 1·`style.width=…+"px"` 2 확인.
- 실기기 확인 = heymanerp 관리자 대시보드 자금현황(실데이터)에서 폰으로. 로컬 샘플 DB 에 재현용 통장 마감잔액 3건(10-08·10-10·10-13) 추가됨. 가이드 소스 `notion-guide-publish.php` 통관서류 알람 callout 에 폰 한 줄 추가(dev `154a449e`, Notion 발행은 Codex). 미배포 앱코드 = **0건**.

## 2026-10-13 — board 요청 「거절」 씬 + 기본정보탭 등록정보 배치 `46627df1` (3사 동시, 코드 4커밋, 마이그 1)

- dev `508b6b2a`(거절 씬) · `2463fd40`(since tz) · `0c86e032`(감사로그 한글 라벨) · `408c0dea`(기본정보 배치) → master `3bb5d887`·`9d4bb6ef`·`53322e66`·`46627df1`. `cards.json` 충돌 → 삭제 유지.
- 1차 push `53322e66` 은 **CI `tests/ci` 실패로 3사 배포 skipped**(게이트 정상 작동) — `BuyerAccountScreenTest::test_cash_usage_is_capped_and_pages`(「더 보기」 뒤 R3 미표시). 로컬 전체 2회 통과·코드 무관, 재실행 대신 배치 커밋을 얹어 다시 push → 같은 테스트 포함 전부 success ⇒ **flaky**(원인 미확정 — 재발하면 그 테스트의 `set('buyerId')` 뒤 렌더 타이밍을 볼 것).
- 배포 전 로컬 전체: GD 7 오진 해소 뒤라 실패 0(병렬 rename 경합 1 → 순차 통과). deploy 런 38332091561 잡 5개 success. 3사 서버 `46627df1`, `add_reject_to_board_requests` Ran, `reject_reason` 컬럼 존재.
- board 쪽: 칩 수정 `42c92be` 가 10-13 10:02 선배포(거절 → 빨간 「거절」+사유). ERP 가 뒤따름(순서 준수). 웹푸시는 board VAPID 미설정이라 아직 no-op.
- 거절 흐름 운영 확인 = 첫 실제 거절 건이 생기면 board 칩까지 이어지는지 본다(heymanerp open 요청 현황은 위 open= 값).

## 2026-10-22(2차) — master `ae3ddb15` · 마이그 2

jin «배포하고 실무자가 고치게 하자». cherry-pick 5건(dev `305263cd`·`4e48bac3`·`376cf724`·`4835cc81`·`51ca8262`).
- 사진 확대 화면 좌우 넘기기(버튼·←/→·스와이프).
- 연동 B — purchase-sync `transport_fee_usd`·`usd_exchange_rate` 메모 수신(버전 그대로). 마이그 `2026_10_22_000001`(vehicles.usd_exchange_rate).
- 통장 잔액 — 외화 계좌에 원화가 같이 기록되던 버그 수정 + 외화 계좌 원화 경고 + 표 「숨김」→「수정」(수정·삭제·감사). 마이그 `2026_10_22_000002`(cash_accounts.is_foreign, 구분 「외화」 백필 → heymanerp 1 · ssancarerp 2).
- 확인: 로컬 병렬 3,466 pass · 잡 5 green(run 39743577740) · 3사 SHA `ae3ddb15` · `/login` 200 · 배포 뒤 `view:clear`(www-data)+`chmod` · 16:58 캐시 권한 오류 각 1건(정리 직전) 뒤 5분 0건.
- 🅿️ heymanerp 10-22 원화 합계 2배(외화 계좌 KRW 13,549,873, `cash_account_balances.id 143`) = **실무자가 「수정」으로 원화 칸 비우고 저장**(jin 결정). 운영 쓰기 안 함.

## 2026-10-23 — master `af2807b3` · `a30b1ffb` · `c54bd995` (마이그 1)

- 오전 `af2807b3`: 바이어 「신규」 뱃지 30일 · 차량관리 「미수금」 토글.
- 낮 `a30b1ffb`(마이그 `2026_10_23_000001` purchase_balance_payments.proof_path): 매입대금 📨 이체확인증 창(붙여넣기·파일·없이) + v3 버튼 준비(BizM 승인요청 3사) · karaba 알림톡 점검 기준 · 지급 줄 감사(PaymentAudit)+차량 감사 칸 21 · 로그 한글 정리 · 엑셀 메모리 한도 올리기만.
  - ⚠️ 첫 런 39897412997 = CI 메모리 초과로 배포 skipped — VehicleExportController 가 memory_limit 을 1G 로 **낮추던** 것. 고쳐 재런.
  - 수동 정리 없이 관찰 → 3사 각 1건 13:10:4x = `ViewCacheCommand`(ubuntu 가 www-data 파일을 못 덮어씀, 사용자 무영향).
- 저녁 `c54bd995`(19:57 push, 업무시간 밖 — jin): 미수 되살아나면 확정 전 정산 정리(3화면 공통) · **deploy.yml view:cache → `sudo -u www-data`** · 통장 잔액 원화 환산 줄·「통장 합계」 카드.
  - 배포 전 접속 확인: ssancarerp 최영숙 1명(30분 저장 0건).
  - ✅ 잡 5 green · 3사 SHA `c54bd995` · `/login` 200 · **권한 오류 8→8(배포 중 0건)** · islands = www-data:www-data. 배포 뒤 수동 정리 안 함.
  - 곁다리: ssancarerp 15:31 DB 연결 끊김 3줄 = 06:31 UTC 자동 보안 업데이트(알려진 정상).

## 2026-10-24 — 서버 설정 변경(코드 배포 없음): 3사 자동 보안 업데이트 시각 15~16시 → 02:30~02:45 KST

jin «(나) 진행» — 새벽 점검 10-24 ④(ssancarerp 10-23 15:31 DB 2초 끊김). 원인 확정 = `apt-daily-upgrade.timer`(우분투 기본 06:00 UTC + 60분 랜덤 = **매일 15~16시 KST**)가 `zlib1g` 등을 설치하면 needrestart 가 MySQL 을 재시작한다(이번 heymanerp 에서 journal 로 직접 확인 — 아래).
- 적용(3사 동일, `sudo tee`): `/etc/systemd/system/apt-daily-upgrade.timer.d/override.conf` = `OnCalendar=*-*-* 17:30` + `RandomizedDelaySec=15m` + `Persistent=false`. 창 고른 이유 = DB 덤프 16:30 UTC(01:30 KST) 뒤 · karaba 백업 18:00 UTC · 새벽 점검 03:30 KST · 캐시 재계산 05:00 KST 앞. 다음 실행 3사 17:33~17:35 UTC 확인.
- 🚨 **내가 만든 영향 1건**: 첫 적용 때 `Persistent=true` 인 채 타이머를 restart 하자 「어제 17:30 회차를 놓쳤다」로 판단해 **즉시 실행**됐고, heymanerp 만 어제 못 받은 `zlib1g` 를 설치하며 MySQL 이 **01:31:40~44 UTC(10:31 KST) 4초** 재시작됐다. laravel.log DB 오류 0 · nginx 5xx 0 — 사용자에게 닿지 않음. ssancarerp·karaba 는 설치할 패키지 없음. 그래서 `Persistent=false` 를 추가해 재적용(두 번째 restart 는 LastTrigger 유지 — 재실행 없음). 교훈 = SKILLS §8 #125.
- 같은 날 확인(읽기 전용): ssancarerp 알림톡 실패 4건 = 1건(179다1793 말소 안내 4회 클릭, 수신자 카톡 없음 K119 → 문자 대체가 **BizM 문자 발신 IP 미등록 M140**). 3사 IPv4 발신 IP = heymanerp `52.79.200.151` · ssancarerp `54.116.7.83` · karabaerp `15.164.91.242` → jin 이 BizM 에 등록 → 검증 = 같은 번호로 179다1793 말소 안내 재발송(jin «그냥 보내봐», 로그 24153, super 계정 명의) **`sent`** — 직전 4건이 송신 응답에서 바로 M140 을 돌려줬던 것과 달리 수락됨 ⇒ 등록 반영. 실제 도착은 익일 `alimtalk:poll-report`. heymanboard 「ERP에서 지운 차」 2대(366저1274 #356·109저3131 #357) = 09-30 00:30 무인 생성 → 같은 날 09:41·09:49 이다은 삭제, 재등록·참조 0.

## 2026-10-26 — master `12df1042` · 마이그 0 (업무시간 긴급, jin «가로 해줘»)

- 증상: ssancarerp 채권관리가 안 열림 — 09:47~10:15 `Allowed memory size 134217728 exhausted` 15회(박수정·사용자 3·1). 서버·DB·fpm 정상, 로그인 200.
- 원인: `receivables/index` `summary()`(KPI) 가 판매 차량 **전량**을 `get()->sum(접근자)` 로 올림 — 날짜 필터 기본값이 없어 ssancarerp 5,351대. 운영 실측 피크 **125MB**(한도 128M 바로 아래) → 차량이 늘며 임계를 넘은 것. 코드 변경 때문이 아님(heymanerp 294대·karaba 무영향).
- 고침(dev `9f174138` → master `12df1042`): 전량 로드 5곳을 `lazyById(500)` 묶음 합산으로. 접근자 단일 출처 유지(§13 — SQL 로 안 옮김). 운영 실측 두 방식 합계 동일 · 피크 125MB→**24MB** · 0.4초 동일. 정적 가드 `ReceivableSummaryStreamsTest`.
- 확인: 로컬 병렬 3,490 pass · deploy 런 40255297098 잡 5 success · 3사 SHA `12df1042` · `/login` 200 · 배포 뒤 메모리 오류 0(마지막 10:15, 배포 전).
- 선택지는 (가) 즉시 3사 배포 / (나) ssancarerp fpm 256M 임시 + 저녁 배포 — jin (가).

## 2026-10-26(2차) — master `c01f91a9` · 마이그 0 (jin «컬럼 오름차순/내림차순 이거 배포해줘»)

- dev `3f171212` cherry-pick(dev 전용 `scripts/notion-cards/cards.json`·`notion-guide-publish.php` 는 master 에서 삭제 유지). 재고관리·채권관리 헤더 겹침 정렬(`App\Support\StackedHeaderSort`, 차량관리와 같은 규칙) + 재무처리 매입 지급 락 문구 「50%」→설정값 + `Vehicle::SALE_TOTAL_SQL`.
- 확인: 로컬 병렬 3,499 pass · deploy 런 40261781604 잡 5 success · 3사 SHA `c01f91a9` · `/login` 200 · 배포 뒤 production.ERROR 0(각 서버 마지막 오류는 배포 전 것).
- ⚠️ 오늘 업무시간 배포 2회(10:39 긴급 + 12:5x 기능) — jin «한번에 해야 되는데». 이후 규칙 = 긴급 아니면 저녁에 그날치 한 번(메모리 feedback_master_deploy_confirm).

## 2026-10-26 — 저녁 배포 대기 묶음(마이그 0) — 코드 완료, 미배포

jin «배포할 거 잘 묶어서 갖고 있어. 저녁에 배포하게». dev 커밋 5개:
- `73c2ede7` 채권관리 🚢 운항중 / ⚓ 도착예정 토글 · `2cb12f2b` 도착 임박 잔금 안내 배별 묶음(설정 10일) + 도착 후 미수 주간 요약(신규 템플릿 `erp_arrived_unpaid_weekly`, 3사 BizM 승인요청 완료 — 승인 뒤 tmplId) · `da155728` 통장 마감잔액 기준일 ‹ › 화살표
- 과입금 잡손실·회사이익 전환 collector_id 버그(ssancarerp 박수정 5회 FK 실패, §8 #126) · 사용자관리 권한 하위 묶음 칩 + 두 열 카드
- 배포 뒤 확인: ssancarerp 334소8009(7367) 는 최영숙이 13:39 에 전환 완료(업무관리자라 통과) — 박수정 재시도 불필요.

## 2026-12-03 (5) — master `1f1e9e42` · 마이그 0 · 2차 정산 일괄 마감 명령 · 관리자 대시보드 위젯 설정 버그 · 재고관리 영업 범위 (jin «배포해줘», 17시)

- run 47062836898 잡 5개 success · 3사 서버 `1f1e9e42` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,202 통과(건너뜀 1). cherry-pick 3커밋(dev `c9fee0b0` · `91c764eb` · `f5525664` — config/column_labels.php 자동 병합, 결과 확인함), 문서 dev `2d3848aa`.
- **2차 정산 일괄 마감** — jin 12-03 «10월 것은 서버에 적용해 줘. 비용대기 → 최종마무리로 해 주고, 이월되게» · «둘 다. 그대로 진행».
  - `App\Services\SecondaryCloseService`(blocker · closeOne) = 화면과 명령의 단일 출처, 한 트랜잭션. 명령 `settlements:close-secondary`(`--month`|`--until` · `--only` · `--no-carryover` · `--by` · `--apply`). 규칙 = `docs/core/money-4-secondary-lock.md` §2.
  - 배포 직후 미리보기(변경 없음) `--month=2026-10 --only=waiting`: ssancarerp 대상 430 · 건너뜀 0 · 이월 6건 −162,646(담당자 #24 — 148로4853 −37,949 · 284라1237 −34,903 · 185주9117 −31,849 · 187다9281 −24,594 · 69우3023 −21,264 · 24보8357 −12,087) / heymanerp 대상 39 · 건너뜀 0 · 이월 4건 −28,260(담당자 #9 — 4대 각 −7,065).
  - 이월 6건의 원인(ssancarerp 실측): 전부 환차 — 5건은 게이트 예외로 11-09 에 먼저 지급한 뒤 남은 돈이 판매환율보다 낮은 환율로 입금(11-18~30), 24보8357 은 과입금 22유로를 11-25 에 회사이익으로 전환하면서 입금 줄 금액이 고쳐져 실제 입금 환율(1,474.97)이 적용됨(지급 때는 판매환율 1,497).
  - 범위 결정(jin 12-03): 귀속 9월까지 = 이월 없이 최종 마무리(ssancarerp 805 · heymanerp 114 — 아직 실행 안 함) / 귀속 10월 = 이월 붙여 마무리 / 귀속 11월부터 = 실무자가 새 필터 축으로(주말 작업).
- **관리자 대시보드** — jin 제보(ssancarerp): 「전월을 누르면 위젯 설정이 뜨고 화면이 멈춘다, 새로고침하면 정상」. 로컬 브라우저로 재현: 풀 로드는 정상, 다른 메뉴에 갔다가 돌아온(wire:navigate) 뒤 첫 서버 요청(전월 · 30초 poll)에서 발생. 원인 = 본문 인라인 스크립트의 맨 위 `const` 가 두 번째 실행에서 「이미 선언됨」으로 스크립트를 죽임 → 옛 `adminDashboard` 가 남아 x-data 가 비고 패널 숨김이 풀림. `var` 로 바꾸고 같은 절차로 오류 0 확인. 가드 `AdminDashboardChartReadyTest::test_inline_script_survives_being_run_twice`. 같은 모양일 수 있는 화면(카톡자동화 · 차량 관리 · 재고관리)은 미확인.
- **재고관리** — 영업 계정에게 금액 카드 4장 · 담당자 칩 · 미배정 띠 · 담당자 고르는 칸이 회사 전체로 나오던 것을 본인 범위로(목록 · 탭 건수와 같은 식). 컨사이니 고르는 칸은 볼 수 있는 바이어의 것만. 관리 · 수출통관 · 재무 · 관리자급은 종전과 같다. 조사 결과(역할 × 보이는 것)는 12-03 대화 보고.

## 2026-12-03 (4) — master `70069161` · 마이그 0 · 알림톡 로그를 최고관리자 · 업무관리자까지 열기 · 「건너뜀」 줄이 쌓이지 않게 (jin «배포해줘. 다 확인했다», 15시)

- run 47046215321 잡 5개 success · 3사 서버 `70069161` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,196 통과(건너뜀 1). cherry-pick 2커밋(dev `866a2038` · `8af5ce61` — routes/web.php · sidebar 자동 병합, 결과 확인함), 문서 dev `5798f707`.
- **알림톡 로그 화면 = 업무관리자 이상**(`canAccessAdmin` — super · admin · manager. 구: 시스템관리자 전용, 07-28). jin «나만 보니까 오류 난지 뭔지 모르는 것 같네».
  - 라우트(`admin` 미들웨어) · mount · 「확인」 · 「전체 확인」 · 사이드바 메뉴 · 뱃지가 같은 게이트. 관리 · 재무 · 수출통관 · 영업은 403 그대로.
  - **알림 본문은 시스템관리자에게만**(사유 칸의 본문 앞 40자와 title) — 대표용 자금보고(통장 잔액) · 월결산(회사이익) 본문이 로그에 남아 있어서. 실패 사유 · 재발송 · 대체문자 표시는 누구에게나. jin 이 로컬에서 최고관리자 계정으로 확인함.
  - 알림톡 안내(수신자 · 주기 설정)는 그대로 시스템관리자 전용. 규칙 = `docs/core/role.md` §2.
- **「건너뜀」 줄 정리** — jin «건너뜀은 쌓일 필요는 없을 것 같은데».
  - 실측 12-03: ssancarerp `alimtalk_logs` 31,214줄 중 skipped 22,933줄. 최근 30일 = 신규 차량 등록(꺼짐) 767줄 · 월결산 「승인 전이라 대기」 24줄 · 월정산 완료(꺼진 날) 5줄 / heymanerp 신규 차량 12줄 · 월결산 대기 12줄.
  - `BizmAlimtalkService::send` — 꺼짐 · 미설정이면 줄을 저장하지 않는다(돌려주는 값 status=skipped 는 그대로, 발송 · 과금 없음도 그대로). 정기 알림은 10-19 부터 커맨드가 먼저 걸렀고, 이번은 그 자리에서 보내는 알림(신규 차량 등록 · 월정산 완료 등).
  - `alimtalk:monthly-closing` — 「승인 전이라 대기」는 같은 사유 한 줄만(구: 승인될 때까지 매일 · 받는 사람마다).
  - 이미 쌓인 줄은 그대로 둠(삭제는 운영 쓰기 — jin 지시 없음).
- 12-03 낮 문의: ssancarerp 입금완료 안내 1건 미도달(차량 16두9265) = 알림톡 K119(카카오톡 사용자 아님) → 대체문자 M505(착신가입자 없음) — 딜러 번호 오기 또는 해지 번호. 담당자가 번호 확인 뒤 재발송.

## 2026-12-03 (3) — master `7498ce07` · 마이그 0 · board 선적요청 후보(/shippable)에서 이미 출항한 차 제외 (jin «배포해줘», 14시)

- run 47036776692 잡 5개 success · 3사 서버 `7498ce07` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,194 통과(건너뜀 1). cherry-pick 1커밋(dev `e580fc4e`), 문서 dev `3f11c635`.
- **무엇** — jin(board 세션에서) «배에 타서 바다 위인 차는 board 선적요청에 안 떴으면». `ShippingRequestController::shippable()` 에 「`shipping_date` 가 비었거나 > 오늘 23:59:59(`Vehicle::departedDateBoundary`)」 조건. ETA 는 안 본다. 응답 모양 그대로(건수만 준다), board 코드 변경 없음(가이드 문구만).
  - 🚫 `scopeDeparted` 통째로 쓰지 않았다 — 그 안의 `warehouse_out_date` 는 종전 금지 그대로(반입지 없이 출고일만 찍힌 차).
- **실측** — 배포 전(12-03 14시경, 조건 재현): ssancarerp 후보 4,704대 중 선적일 ≤ 오늘 4,298대(91일+ 3,798 · 엑셀 적재 3,822 · 거래완료 3,742, 영업 한 사람 최대 590대) · heymanerp 140 중 95 · karabaerp 148 중 0. 배포 뒤(배포된 `shippable()` 을 영업마다 호출): ssancarerp 합 395대(19명, 최대 82) · heymanerp 45대(3명, 최대 41).
- ⚠️ **알고 가는 것(jin 에게 보고 · 승인)** — 선적일은 예정일로도 적는다: 예정일이 지났는데 실제로 안 떠난 차는 ERP 에서 날짜를 고칠 때까지 후보에 없다 · 떠난 뒤에는 board 에서 묶을 수 없다. 「후보에 차가 안 보인다」 제보가 오면 그 차의 선적일부터 본다.
- 가드 `BoardShippableScopeTest::test_vehicles_that_already_sailed_are_not_candidates` · 스펙 `docs/integration/board-portal-api.md` §5-1.

## 2026-12-03 (2) — master `72a60e64` · 마이그 0 · 관제센터에 회사별 알림톡 발송량(7일 날짜별 · 오늘 많이 나간 알림 · 급증 주의) (jin «배포해줘», 12시)

- run 47026720328 잡 5개 success · 3사 서버 `72a60e64` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,193 통과(건너뜀 1). cherry-pick 1커밋(dev `77eb6f88`).
- **관제센터 알림톡 발송량** — jin «컨트롤센터에 알림톡 얼마나 보내는지 각 회사별 숫자를 볼 수 있게».
  - `OpsSummary::links()` 에 선택 키 2개: `alimtalk_days`(오늘 포함 7일 — 토·일도 싣는다, jin «7일 맞아» · status=sent 만) · `alimtalk_top_today`(상위 5종, 후속본 _v2·_v3 은 원래 이름으로 합침).
  - 화면: 회사 카드 「서버 · 연결 API」 안, 「알림톡 오늘 N건」 줄 아래에 요일별 숫자 + 막대와 「오늘 많이 나간 알림」 한 줄. 옛 서버 응답(키 없음)이면 안 그린다.
  - 이상 감지 ⑪ 「알림톡 급증」(주의): 오늘 보낸 건수가 최근 14일 평일(보낸 날만) 평균의 1.5배를 넘고 50건도 넘을 때(`ALIMTALK_SURGE_RATIO` · `ALIMTALK_SURGE_MIN`). 평일 기록 3일 미만이면 판단하지 않는다.
  - ⚠️ 이 파일은 `@php(…)` 한 줄 방식을 쓴다 — 같은 파일에 `@php … @endphp` 블록을 넣으면 컴파일이 깨진다(이번에 한 번 걸림).
- 🔎 **12-03 운영 실측(알림톡 건수)** — ssancarerp 평일 하루 약 310건, 그중 board 요청접수가 약 70%(7일 1,145건 = 요청 140통 × 평균 8명: 평일 낮 규칙이 관리 · 업무관리자 · 재무 9명). heymanerp 는 하루 약 26건. 꺼 둔 알림(heymanerp 정산대기 · 픽업 / ssancarerp 신규 차량 · 정산대기 · 픽업)이 나간 기록 0건 — 로그의 「신규 차량 727」은 전부 skipped.
  - jin 이 12-03 화면에서 바꿈(ssancarerp): board 요청 평일 낮 = 재무 2 + 관리 1(개별 지정) · 야간 · 주말 = 대표만 / 판매미입금 = 주 1회 화요일 / 신규 차량 수신자 비움. 예상 = 평일 하루 약 155건.
  - 주기 판단 근거(최근 90일, 목록에 머문 날): 판매미입금은 지금 목록의 78~87% 가 14일 넘게 머문 차(주 1회면 한 번도 안 실리는 차 ssancarerp 13% · heymanerp 1% — 6일 안에 입금된 차) / 매입미지급은 6일 안에 빠지는 차가 66~82%(주 1회면 33~37% 가 한 번도 안 실린다 → 매일 유지).

## 2026-12-03 — master `1634cbaa` · 마이그 0 · 현대A1 명세서는 머리글로 「청구금액」 열 찾기 · 관제센터 이상 감지에 「(새로)」와 미수 급변 원인 후보 (jin «배포해줘», 11시)

- run 47016183454 잡 5개 success · 3사 서버 `1634cbaa` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,191 통과(건너뜀 1). cherry-pick 2커밋(dev `242b2403` · `f7df4e23`).
- **현대A1 명세서(탁송비)** — 11월분부터 실비가 3칸으로 나뉘어 열이 2개 늘었다(L 공급가 · M 부가세 · N 청구금액, 싼카 파일은 시트 「요약 · 통합 · 싼카1~4 · 이용빈」).
  - 종전 L 고정이면 부가세 빠진 공급가가 들어가고, 첫 시트가 「요약」인 파일은 0건이었다.
  - 이제 머리글 「차량번호」 + 「청구금액」(옛 서식은 「합계」)이 같은 줄에 있는 **첫 시트**를 읽는다(`Vehicle::TOWING_IMPORT_LAYOUTS['hyundai_a1']['headers']` · `locateStatementColumns`). 담당자별 시트는 다시 세지 않는다. 못 찾으면 0건 + 안내(좌표로 추측하지 않는다).
  - 3사 공통(회사 분기 없음). 구천육 · 데일리 · 디케이로지스는 종전대로 좌표 고정.
  - 실측(12-03 배포 전): ssancarerp 12-02 18:03 탁송비 227대 15,053,500원 = 11월 파일 청구금액 합과 일치(옛 서식으로 옮겨 올린 것으로 추정). heymanerp 는 11월분 미기입(2대 · 청구금액 71,500 / 공급가 65,000) — 배포 뒤 원본 그대로 올리면 된다.
- **관제센터 이상 감지**(`OpsSummary::anomalies`) — jin «어떤 차량인지 정보가 없네? · 추가된 표시가 없으니 보기 어렵다».
  - 판매가 단위 의심: 어제 0시 뒤 등록 · 수정된 차에 「(새로)」, 5대를 넘으면 「외 N대」. 결과를 저장하지 않아 「어제 목록과 비교」가 아니라 수정 시각으로 본다(무관한 칸을 고쳐도 하루 붙는다).
  - 미수 하루 급변(늘어난 때만): 앞 스냅샷 날짜 뒤 등록 · 수정된 미수 1억 이상 차를 큰 순으로 3대(`jumpSuspects`) — 후보다(합계 스냅샷에는 차량이 없다).
  - 🔎 12-02 실례(운영 실측): heymanerp `01버3412`(12-02 13:01 board 연동, EUR 판매가 5,000,000 × 1,426 = 71.3억 · 매입가 5,000,000) · ssancarerp `242어5573`(12-02 12:41 board 연동, EUR 11,950,000 × 1,425 = 170.3억 · 매입가 11,950,000). 둘 다 판매가 = 매입가 = 원화 금액인데 통화가 유로. jin «사람 실수 — 확인되면 바로잡으면 된다»(board 쪽 차단은 하지 않기로). 고치는 것은 담당자.
- 로컬 미리보기 데이터: 차량 `OPSDEMO-1` + `cash_snapshots` 2026-12-03 줄(메모리 `project_local_demo_data`).

## 2026-12-02 (4) — master `58874cf2` · 마이그 0 · 알림톡 발송 주기 2차(주 1회 · 4종 추가 · 빈틈 2개) · board 클레임 요약에 그 차 마진 (jin «배포해줘», 16시)

- run 46835371621 잡 5개 success(16:54 끝) · 3사 서버 `58874cf2` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,187 통과(건너뜀 1). cherry-pick 2커밋(dev `dd59a06c` · `c7065037`).
- **알림톡 발송 주기 2차** — jin 12-02 «바로 넣어도 되는 것 4종 먼저 · 채권현황 주기 기능 빈틈 수정 · 알림톡은 이미 결정 끝난 일».
  - 선택지 = 매일 / 주 1회 / 2주에 한 번(`AlimtalkSchedule::INTERVAL_DAYS`).
  - 주기를 고를 수 있는 알림 = 채권현황 + **매입미지급 · 판매미입금 · 일일요약 · 보증금매입초과**(`INTERVAL_CODES`). 보증금매입독촉은 같은 커맨드지만 매일 그대로(5일 창).
  - 🚫 넣지 않은 것과 이유(코드 분석 + 운영 30일 실측): 선적임박(창 6일) · 보증금독촉(창 5일) = 주기가 창보다 길면 한 번도 안 실리는 차가 생긴다 / 말소필요 = 며칠째인지에 따라 받는 사람이 넓어지고 반복률도 20~25% 로 낮다 / ETA 잔금(창 11일 — 2주 불가) · 도착후미수(승인 문구에 「매주」) · 자금보고(비교 기간 7일) · 주간요약(이번 주 집계) · 월결산(이미 월 1회).
  - 실측 반복률(같은 차가 어제도 실린 비율, ssancarerp / heymanerp): 판매미입금 80% / 84% · 매입미지급 = 매일 글자까지 같음 · 선적임박 62% / 81% · ETA 9% / 75% · 말소필요 25% / 20%.
  - 빈틈 ① 첫 발송일은 평일만 저장(`validAnchor` — 예약이 평일에만 돌아 주말을 고르면 그 요일엔 안 나갔다) ② 보내는 날을 통째로 놓치면 다음 실행 날에 따라 보낸다(`alimtalk_interval_last_{code}_{set}` 에 마지막으로 보낸 날, 커맨드는 `claim()` 을 부른다 — 주기는 첫 발송일 기준 그대로).
  - 미설정 = 종전대로 매일. 채권현황에 jin 이 넣어 둔 설정(싼카 · 헤이맨 2주 · 첫 발송 12-14)은 그대로 이어진다(12-03 `dueOn` = false 실측).
- **board 클레임 요약에 그 차의 마진** — board 세션 요청(jin 이 양쪽 대화에서 승인). `/buyers/{id}/summary` 의 `vehicle` 블록에 `margin_rate` · `total_margin_krw`(그 차 정산 행 값 그대로 · karaba 는 영업이익 · 정산 없음 · 내수 = null). 금액이 나가는 곳은 이 한 칸뿐 — /settlements · /payout-batches 는 그대로. 스펙 §21. board 세션에 SHA 회신함.

## 2026-12-02 (3) — master `29202502` · 마이그 0 · 채권현황 알림톡 발송 주기를 회사별로(매일 / 2주에 한 번) (jin «배포해줘», 15시)

- run 46826372394 잡 5개 success(15:49 끝) · 3사 서버 `29202502` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,184 통과(건너뜀 1). cherry-pick 1커밋(dev `b7bd5704`).
- 계기 = jin 12-02 «대표가 많은 내용을 볼 필요 없다 — 채권현황은 2주에 한 번 · 일일요약과 말소필요는 상무 · 부장까지». 받는 사람 두 건은 jin 이 서버에서 직접 저장(실측: ssancarerp · heymanerp 일일요약 = 상무 · 부장, 12-02 15:18 / 말소필요 = 관리 · 업무관리자 + 상무 · 부장, 11-30). 주기만 코드가 필요했다.
- 알림톡 안내 화면의 채권현황 칸에 「발송 주기」(매일 · 2주에 한 번 + 첫 발송일, 받는 사람과 같은 [저장]). 2주 주기 = 첫 발송일과 그 뒤 14일마다만 보내고 그 밖의 날은 커맨드가 조용히 끝난다(건너뜀 행 없음). 미설정 · 첫 발송일 없음 = 종전대로 매일. 후속본(v2)은 구 코드 설정을 같이 본다. 단일 출처 `AlimtalkSchedule::dueOn`/`nextDue` · 키 `alimtalk_interval_erp_receivable_status_{set}` · `alimtalk_interval_anchor_…`. 가드 `AlimtalkSendIntervalTest`.
- ⚠️ **배포만으로는 주기가 안 바뀐다** — 두 회사 설정 입력(첫 발송일)은 jin 답 대기(제안 12-07 월). 받는 사람 전원(최고관리자 3 + 시스템관리자)이 같은 주기가 된다(회사 전체 집계 알림이라 사람별 주기는 없다).

## 2026-12-02 (2) — master `6bf62cb8` · 마이그 0 · 채권관리 「입금」 환율 수정 · 금액이 안 바뀐 수정은 현금 재검사 안 함 · 사람 칸 콤보 · 은행 서류 숫자 갱신 (jin «배포해줘», 14시)

- run 46816409486 잡 5개 success(14:29 끝) · 3사 서버 `6bf62cb8` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,179 통과(건너뜀 1). cherry-pick 1커밋(dev `972b6b0c`).
- **채권관리 「입금」 줄 환율 수정** — jin «환차 정산은 안 해도 회사 매출을 정확히 적으려면 판매가에 넣은 환율로 계산해야 하는 금액이 이따금 있다»(계기 = ssancarerp 117소1004 USD 20,000, 12-02 입금 · 자동 환율 1,329 · 확정). 자동 기록 기간에도 **이미 있는 「입금」 줄의 [수정]**에서는 환율 칸이 보이고(입금 줄에 적힌 값이 채워져 나온다), 값을 바꿔 저장하면 그 값이 적힌다 — 확정 줄도. 출처 두 칸은 비워 「사람이 적은 값」으로 남고 `amount_krw` 다시 계산. 새 줄 · 판매 탭 · 재무처리는 종전대로 자동, 2차 마감 차는 종전 가드. 통로 = `ReceivableHistory::$manualDepositRate`(그 저장 한 번). 규칙 = `docs/core/money-2-fx.md` §4.
- ⚠️ 환차 포함 정산(운영 = 11월 귀속, 12-10 지급분)의 차에서 입금 환율을 고치면 담당자 정산액이 같이 바뀐다. 로컬 실측(BLDEMO-X-1, 5,000 USD 1,400 → 1,420): 실입금 원화 +100,000 / 환차 포함 = 총마진 +90,000 · 프리랜서 실지급 +45,000 · 회사이익 +45,000(사내직원은 회사이익 +90,000) / 환차 제외 = 담당자 0 · 회사 몫 환차 +100,000. 매출액(판매가 × 판매환율)·미수는 안 바뀐다.
- **「수정인데 현금이 부족합니다」** — 바이어 현금 원장을 쓰는 회사에서 채권관리 수정이 매번 현금을 다시 검사해, 현금 기재 없이 확정된 입금 줄은 환율 · 날짜 · 비고만 고쳐도 막혔다(원래 있던 빈틈, 환율 수정이 열리며 드러남). 금액이 바뀐 때만 `resyncAfterRawUpdate`.
- **사람 칸 공용 콤보** — 채권관리 차량 창의 회수 담당자 · 채권담당자를 `<x-erp.combobox>`(deferred)로.
- **은행 서류** — 모아 보내기에서 줄을 × 로 지운 뒤 목록 위 [은행 서류 보내기] 숫자가 새로 고치기 전까지 그대로이던 것(같은 날 낮 배포분의 빈틈, 씬 점검 초안이 찾음) → `bank-remittance-done` 신호.
- 업무 가이드 `receivables` 글 한 단락(그림 그대로).
- 같은 날(dev 전용 `d8fcb499`): 씬 점검 2편 추가 — `settlement-gate-candidates`(정산 처리 「예외 대상」 창) · `bank-documents`(모아 보내기 × 삭제). 계기 = 그날 찾은 버그가 전부 씬 점검 밖이었다. 묶음 실행기로 각 1회 통과, 전체 묶음(37편) 첫 실행은 12-05(토) 자동 점검.

## 2026-12-02 — master `95ba0d04` · 마이그 0 · 예외 대상 모달 · 명세서 합계 · 환율 자동 기록 5건 · 은행 서류 항목 삭제 · 누적검색 범위 · 닫기 단추 공용 (jin «배포해줘», 12시)

- run 46799996086 잡 5개 success(12:16 끝) · 3사 서버 `95ba0d04` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,177 통과(건너뜀 1). cherry-pick 1커밋(dev `ff9bc4fa` — 차량관리 · 정산 · 은행 서류 화면에 여러 건이 겹쳐 한 커밋).
- **정산 처리 「예외 대상」 모달** — 검색 칸의 글자를 끌어 고르다 바깥(어두운 배경)에서 손을 떼면 창이 닫히던 것(실무자 제보 «다른 차량 검색하면 창이 사라진다», 로컬 재현) → 누르기 시작도 바깥일 때만 닫는다. 예외 처리 뒤에는 검색어를 지우고 전체 목록 첫 쪽으로. 이전/다음 단추 키움. ⚠️ 같은 닫기 방식(`wire:click.self`)이 다른 모달 18곳에 남아 있다 — 입력 칸이 있는 모달이면 같은 일이 생길 수 있다(손대지 않음).
- **명세서 기입 합계** — 미리보기의 「매칭 N대」 옆에 합계(실제로 기입될 금액), 정산 마감 · 미매칭이 있으면 그 합계와 「명세서 전체」. 탁송 · 면허 · 캐리 · 보험 공통. 업무 가이드 `secondary-settlement` 글 · 03번 그림.
- **판매잔금 환율 자동 기록(12-02 점검 5건)** — ①엔화는 100엔당 수집값을 버림 뒤 ÷100(831.35 → 8.31, `FinalPayment::rateUnit`) — 운영 2사에 엔화 차 0대, 1엔당 가정은 jin 확인 대기 ②입금일을 치는 도중의 미완성 날짜는 조회 · 경고 안 함(ssancarerp 12-01 14:57 「환율 없음」 3줄이 이것) ③재무처리 「수정」에서 미확정 줄 입금일을 바꾸면 환율 다시 적음 ④환율이 빈 미확정 줄은 재무 확정 때 채움 ⑤채권관리에서 금액만 고쳐도 `amount_krw` 맞춤 · 못 찾으면 출처 두 칸도 비움. 규칙 = `docs/core/money-2-fx.md` §4.
- **같은 날 실측(읽기)** — ssancarerp 11월 귀속 266건 · heymanerp 31건 전부 확정 전 · `fxExcluded()` 전부 false / ssancar 12월 귀속 2건 true / 12-01 이후 새 입금 줄 13건 전부 자동 기록 · 마감값 버림과 일치. ⚠️ 11월 월정산이 승인되면 거기 못 실린 11월 귀속 정산(확정 전이던 완납 차 전부)은 12월로 옮겨져 환차 제외가 된다 — jin 에게 「제출 전에 전부 확정」 안내 권함. 목록 = jin PC 바탕화면 CSV.
- **은행 서류 모아 보내기 항목 삭제** — 줄마다 × 로 안 보낸 건을 통째로 지운다(`BankRemittanceService::removeUnsent` — 이어진 차 전부에서 떼고 파일까지, 차마다 감사 `bank_remittance_removed`). PDF 합치는 중 · 이미 보낸 건은 불가. 업무 가이드 `bank-documents` 글(그림은 그대로 — jin «굳이»).
- **누적검색 범위** — 차량번호 · 차대번호 두 칸만(구: 메인 검색칸과 같은 넓은 검색이라 차대번호 끝자리가 컨테이너 · B/L 번호 등에 걸린 차까지 쌓였다). 메인 검색칸은 그대로.
- **닫기 단추 공용** — `<x-erp.modal-close>`(40×40) 신설, 모달 · 옆 창 26곳 교체. 줄 안의 「지우기」 × 는 작게 그대로. 가드 `ModalCloseButtonTest`. 정본 `docs/design/list-screen-commons.md` §11.
- 챗봇 카드 2장(명세서 기입 · 은행 서류 모아 보내기) · 부서 가이드 누적검색 줄 갱신 — 발행은 야간 배치.

## 2026-12-01 — master `898227d9` · 마이그 0 · 연결 문제로 실패한 알림톡 자동 재발송 · 실패 사유 한글 (jin «배포해줘», 12시)

- run 46566438348 잡 5개 success(12:18 끝) · 3사 서버 `898227d9` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,164 통과(건너뜀 1). cherry-pick 3커밋(dev `03e98f34` · `4cf08cc3` · `f642e01a`).
- **계기** — 12-01 09:00~09:03 BizM 연결 불가(`cURL error 28: SSL connection timeout`)로 ssancarerp 10건 · heymanerp 5건 실패. 정기 알림(채권 현황 · 판매 미입금)은 09:10 따라잡기로 전원 도착, **ssancarerp board 요청 접수 5건은 다시 갈 길이 없어 못 갔다**(같은 요청을 다른 4명은 09:03 에 받음).
- **자동 재발송** — BizM 에 닿지 못한 실패(연결 시간 초과 · 5xx)만 보낸 내용을 암호화해 캐시에 보관(40분) → `alimtalk:retry-failed` 가 5분마다 그대로 다시 보낸다(처음 실패 뒤 30분 안 · 최대 2회). BizM 이 거부한 실패(K101 · K108 등)는 대상 아님. 그 사이 같은 알림이 갔으면(따라잡기 · 사람이 다시 누름) 보내지 않고 그 줄을 확인 처리. 성공하면 **실패 줄이 「발송」으로 바뀐다**(새 줄 없음).
- **로그 사유 한글** — 연결 실패가 영문 원문으로 보이던 것을 「알림톡 서버(BizM) 연결 시간 초과」 등으로(원문은 칸에 마우스를 올리면). 재발송 성공 = 「… → 09:05 자동 재발송(1회째)」 회색, 실패 = 「… — 자동 재발송 2회 실패(09:10)」. 관제 「알림톡 실패」 줄도 같은 사유.
- 알아 둘 것 = 「응답 없이 시간 초과」는 BizM 이 받았을 수도 있어 드물게 두 통이 갈 수 있다(+10분 따라잡기와 같은 위험). 발송 그 자리 재시도(3회 × 15초)는 그대로 — 12-01 board 요청이 약 2분 반 붙잡혔다(줄일지는 jin 결정 대기).
- 같이 = 달이 바뀌면 깨지던 테스트 2건(`ClaimUsageTest` 월초 · `HeymanPayoutImportTest` 「지난달 = 10월」) 날짜 고정 — 없으면 12월 배포가 테스트 게이트에서 막혔다.

## 2026-11-30 (2) — master `dbbe269b` · 마이그 0 · B/L PDF 를 올리면 B/L 번호 자동 기입(선사 7곳) · 사진·첨부 안내 문구 (jin «배포해줘», 18시)

- run 46388279618 잡 5개 success(18:21 끝) · 3사 서버 `dbbe269b` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,156 통과(건너뜀 1, 마지막 커밋 포함 실행). cherry-pick 4커밋(dev `94770327` · `14a3ded8` · `1e6c4168` · `dc982ec3`).
- **B/L 번호 자동 기입** — B/L PDF 를 붙이면 글자층에서 번호를 읽어 **B/L 번호 칸이 빈 차에만** 넣는다(차량 창 B/L 탭 · 서류 일괄 업로드). 그 차의 차대번호가 B/L 에 있을 때만 넣고, 이미 적힌 번호는 안 바꾼다. 파일을 붙일지는 가르지 않는다(못 읽어도 업로드는 종전 그대로). 선사 = CIG · 머스크(`MAEU` + 숫자 9) · ONE · CMA · 하파그 · HMM(`HDMU` 를 붙여 `HDMUSELE…`, jin 확인) · 유코. 번호가 두 종류 이상 잡히면 넣지 않는다. `App\Services\BlNumberReader`.
- 못 읽는 것 = 복합기 스캔본(에버그린 · MSC 샘플이 그랬다 — 전자 PDF 샘플을 받으면 규칙 추가). 발행일·방식(오리지널/써렌더)은 넣지 않는다(jin «B/L 만 넣자»).
- 남긴 것 = ssancarerp 에 HMM 번호를 `SELE…` 로만 적은 차 67대는 자동 기입이 건드리지 않는다(일괄 정정은 운영 쓰기 — jin 요청 때만).
- **사진·첨부 안내 문구** — 「한 번에 30개 · 합계 100MB · 한 개 10MB」(종전 20개·40MB 표기). 서버 한도는 낮에 이미 올려 둠(아래 항목).
- 업무 가이드 = `bl-issue` · `bulk-shipping-dates` 글에 한 문장씩(그림은 그대로).

## 2026-11-30 — master `c958ba6f` · 마이그 0 · 「도착 후 미수 요약」 알림톡에 차량번호 줄 (jin «점심시간이니까 배포해줘»)

- run 46346541349 잡 5개 success(12:28 끝) · 3사 서버 `c958ba6f` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,148 통과(건너뜀 1). cherry-pick 1커밋(dev `28cb0be3`).
- 바이어 줄 아래에 차량번호가 붙는다(미수 큰 차부터 2대, 나머지 「외 N대」). 변수 안쪽만 바뀐다 — 승인 본문 무변경. 번호 줄만큼 길어져 바이어 수 상한(15)에 글자 상한(840자)을 같이 건다.
- 계기 = jin 이 heymanerp 에서 받은 두 줄(각 1대)의 차를 못 찾음 — 알림톡에 번호가 없고 채권관리 검색칸은 바이어 이름을 안 찾는다(「⚓ 도착예정」 버튼·바이어 고르는 칸으로는 나온다). 다음 발송 = 12-07(월) 11:50.
- 같은 날(dev 전용 `7abfdc18`): 씬 점검 러너의 Playwright 경로를 임시 폴더 → `C:\Users\User\.car-erp-tools\pw` 로(11-28 주말 점검이 시작도 못 한 원인), 실행기는 러너 오류도 기록.

- 🖥️ **서버 설정(코드 배포 아님, jin «갯수 올리고», 13:40경)**: 3사 `/etc/php/8.4/fpm/conf.d/99-car-erp-upload.ini` 에 `max_file_uploads = 30` 한 줄 추가(종전 php.ini 20) → `php-fpm8.4 -t` 통과 → `systemctl reload php8.4-fpm` → /login 200(ssancar 는 board 도 200). 사진·첨부를 한 번에 30개까지 고를 수 있다. 화면 안내 문구(40MB → 100MB · 한 개 10MB, 20 → 30개)는 같은 날 (2) `dbbe269b` 로 배포.

## 2026-11-28 (2) — master `1e4f156b` · 마이그 0 · 차량 관리 「데이터 내려받기」 정산 항목도 「정산 처리」 지정을 따른다 (jin «배포해줘», 토요일)

- run 46123727389 잡 5개 success(17:07 끝) · 3사 서버 `1e4f156b` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,147 통과(건너뜀 1). cherry-pick 1커밋(dev `98332a82`).
- 「정산 처리」 지정에서 빠진 사람은 내려받기 창에 정산 항목 묶음이 안 보이고, 주소로 항목을 넣어도 서버가 거른다(`VehicleExportController` · 차량 관리 화면 둘 다 `canSeeSettlementScreen`). 미저장 회사는 종전 그대로.
- jin 결정: 관리는 본인 팀 차의 정산 항목도 엑셀로는 못 받는다(필요하면 업무관리자가 정산 처리·월정산 엑셀을 담당자별로 뽑는다). 관리의 선적요청·나머지 돈 화면 범위 좁히기 = 킵.

## 2026-11-28 — master `2894b8f6` · 마이그 0 · 「정산 처리」 화면 볼 사람 지정 · 공개 범위 표 사람 칸·머리글 고정 (jin «배포해줘», 토요일)

- run 46121412975 잡 5개 success(16:36 끝) · 3사 서버 `2894b8f6` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,146 통과(건너뜀 1, 마지막 커밋 포함 실행). cherry-pick 3커밋(dev `118d6a2f` · `33432c82` · `1be7b70b`).
- **「정산 처리」 볼 사람 지정** — 기능설정 공개 범위 표에 「정산 처리」 칸(설정 키 `settlement_viewers`, `User::canSeeSettlementScreen`). 메뉴 · 화면 진입 · 정산 엑셀 · 대시보드에서 넘어가는 링크를 가른다. 저장 전에는 종전과 같다(재무·관리·업무관리자 이상 전원 체크) — **배포만으로는 아무도 안 가려진다, 회사별로 체크를 빼고 저장해야 적용.** 저장 뒤 새로 만든 계정은 체크해 줘야 보인다. 사내직원관리 · 재무 처리 · 채권관리는 그대로.
- 안 가린 것(jin 결정 대기): 차량 관리 「데이터 내려받기」의 정산 칸(`canAccessSettlement` 그대로) · 월결산 알림톡 「정산관리 바로가기」 버튼.
- **공개 범위 표** — 칸이 11개로 늘어 가로로 밀면 누구 줄인지 안 보이던 것 → 사람 칸(왼쪽)·머리글(위) 고정, 표 높이 70vh 안에서 스크롤.
- 계기 = 권한 리스트 목업을 만들다 「관리는 정산 처리에서 전 영업 정산을 본다」가 드러남(월정산 제출은 업무관리자만 함). 규칙 = `docs/core/role.md` §3. 업무 가이드 해당 없음(기능설정은 시스템관리자 전용).

## 2026-11-27 (3) — master `3593ceec` · 마이그 0 · 카톡 [확인] 지연 수정 · 판매잔금 자동 환율 소수점 버림 · 바이어 클레임 탭 발생·사용 내역 (jin «배포해줘», 저녁)

- run 45992169474 잡 5개 success · 3사 서버 `3593ceec` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,141 통과(건너뜀 1, 가이드 커밋 포함 실행). cherry-pick 4커밋(dev `83e574ab` · `b2ab8672` · `5842f729` · `0a03e793`).
- **카톡 할 일 [확인]·[완료] 3~5초 지연** — 클릭마다 다시 돌던 자동 닫기 판정(`KakaoAutoClose::for`, 글 수 제곱)을 재료 지문이 같으면 다시 쓴다(ssancarerp 실측 2.18초 → 0.12초). 누르면 바로 「처리 중」. ERP 카드 0.7초는 실시간 값이라 그대로. 배포 뒤 nginx `rt=` 재측정은 다음 업무일 사용분으로.
- **판매잔금 자동 환율 소수점 버림** — `FinalPayment::autoRateFields()` 한 곳(1,474.64 → 1,474, 반올림 아님). 수집해 둔 마감환율·대시보드·board `/rates` 표시는 그대로. 12-01 자동 기록 시작 전에 나감(heyman·ssancar 설정 입력 끝, karaba 미설정).
- **바이어 창 클레임 탭** — 통화별 남은 클레임 금액 · 다음에 쓰일 클레임 · 달마다 묶은 발생·사용 내역(읽기 전용, `ClaimUsage::ledger`). 업무 가이드 `buyer-claim` 3단계 추가 · 그림 01·05(jin 로컬 확인 뒤).

## 2026-11-27 (2) — master `60c6b89c` · 마이그 0 · board 바이어 전체 기준 거래·미수 요약 `GET /buyers/{id}/summary` (jin «배포해줘»)

- run 45945476963 잡 5개 success · 3사 서버 `60c6b89c` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,138 통과(건너뜀 1). cherry-pick 1커밋(dev `07cebca0`).
- **바이어 요약 응답** — board 클레임 담당자 창용. 그 바이어에게 판 전체(전 영업) 대수 · 통화별 판매총액·미수·입금률 · 원화 미수 합 · 클레임 차 한 대의 미수. 값은 기존 accessor·캐시 그대로, 연락처·주소·정산·마진·차량 목록 없음, 접근 기록 `board_buyer_summary_read`.
- 🚪 문(jin «클레임이 있는 바이어만» → 실제 구현은 1번 방식 확정): `vehicle_id` 가 그 바이어에게 판 차이거나 ERP 에 그 바이어의 클레임 기록이 있을 때만 200, 아니면 403 `claim_context_required`. board 클레임은 최종 승인 뒤에야 ERP 로 와서(§15) 「ERP 에 클레임이 있다」만으로는 새 클레임 접수 때 못 본다.
- 계기 = ssancarboard 클레임 담당자 계정을 ERP 에서 업무관리자 → 관리로 좁히면 다른 영업 차의 클레임에서 바이어 구매·미수를 볼 곳이 없어짐. 스펙 = `docs/integration/board-portal-api.md` §21(dev `0001c64a`). ERP 화면 변경 없음(업무 가이드 해당 없음).

## 2026-11-27 — master `dea7b3d4` · 마이그 2 · 은행 서류 모아 보내기 · 수정본 올리기 · PDF 한 파일로 합쳐 보내기 · board `/rates` 마감환율 (jin «배포해줘»)

- run 45933848940 잡 5개 success · 3사 서버 `dea7b3d4` · 3사 `2026_11_27_000001_add_invoice_revised_to_bank_remittances` · `000002_add_sent_bundle_to_bank_remittances` Ran · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,137 통과(건너뜀 1). cherry-pick 3커밋.
- **은행 서류 모아 보내기 · 수정본 올리기**(`66d7e725`, dev `07a5081d`) — 차량관리 목록 위 [은행 서류 보내기](숫자 = 안 보낸 건수) → 안 보낸 건을 골라 메일 한 통(며칠 치가 섞여도 됨, 30건·20MB). [수정본 올리기] = 엑셀로 받아 고친 Proforma 로 바꿔 넣음(옛 파일 삭제, 「수정본 · 날짜」 + 파일 이름). 만든 뒤 닫는 버튼 = 「모아 보내기에 담아 두기」 · 안 보낸 건이 있는 차로 또 열면 알림(막지 않음). 계기 = 싼카는 은행에 여러 건을 스캔 PDF 한 파일로 모아 보낸다.
- **PDF 한 파일로 합쳐 보내기**(`dea7b3d4`, dev `abc4dfbf`) — 「보내는 방식」 = 합쳐 보내기(기본) / 건마다 파일 따로. [PDF 합치기] = 전신문 → Proforma 순서로 브라우저가 합친다(`public/vendor/pdf-lib`, 은행 팩스 TIF 는 브라우저만 풀 수 있다), 엑셀 Proforma 는 서버가 PDF 로(`PdfConverter::fromFileBytes`). [내려받아 확인] · 합치는 중 창을 닫아도 계속(화면 위 가운데 진행 띠 · 취소) · 합친 뒤 목록·수정본이 바뀌면 다시 합쳐야 보냄 · 보낸 합친 PDF 보관(서류탭 [보낸 합친 PDF]). 같이 고친 것 = 차량 창을 열면 은행 서류 컴포넌트가 새로 만들어져 열린 창·고른 목록이 초기화되던 것(고정 key).
- **board `/rates` 마감환율**(`6b22c31b`, dev `2f917205`) — 응답에 `closing{date, stale, receive, base}` + `closing_date=Y-m-d`(그날 또는 직전 영업일). 단일 출처 `DailyExchangeRate::closingSummary()`(업무 대시보드 「전날 마감」도 같은 함수 — 동작 그대로). 기존 키는 그대로. 스펙 = `docs/integration/board-portal-api.md` §4-1. board 는 매입예정·전달 대기·구매 화면에 표시(board 쪽 배포는 그쪽 세션).
- 업무 가이드 `bank-documents` 5~11단계(담아 두기 · 수정본 · 모아 보내기 · 보내는 방식 · 백그라운드 합치기) 글·그림 — 코드 커밋에 포함. Notion 카드·재무 가이드 = dev `5f3e636d` · `78bb6c59`(야간 배치 발행).
- 배포 뒤 할 일(jin): **운영에서 한 건 합쳐 보고 PDF 글꼴·쪽 나눔 확인**(수정본 엑셀을 서버가 그대로 PDF 로 바꾸는 길은 이번이 처음). 안 맞으면 「건마다 파일 따로 첨부」로 보내거나 수정본을 PDF 로 올린다. 은행이 한 파일을 요구하는지는 아직 미확인.

## 2026-11-26 (2) — master `000760cb` · 마이그 0 · 은행용 Proforma 엑셀 · 소수점 두 자리 · 합계 수식 (jin «배포해줘»)

- run 45755126995 잡 5개 success · 3사 서버 `000760cb` · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,129 통과(건너뜀 1). cherry-pick 1커밋.
- **은행용 Proforma**(`000760cb`) — PDF 우선(실패 시 xlsx) → 항상 xlsx(jin «PDF 는 수정이 어렵다»). 금액 칸 서식 `$#,##0` → `$#,##0.00`(통화 기호 무관, 빈 칸 포함). 합계 3칸(SUB TOTAL · TOTAL · BALANCE MONEY) = 수식(`=SUM(E18:F{마지막 차 줄})` · 참조) — 줄 금액을 고치면 합계가 소수점까지 따라 바뀐다. 값과 수식 결과가 다르면 값 그대로 둠. 이미 만든 기록(PDF)은 그대로.
- 일반 Proforma(서류 만들기)는 안 바꿈(jin «냅둬»). 업무 가이드 「은행 서류」 문장 · Notion 카드 = dev `4b9612eb`(야간 배치 발행).

## 2026-11-26 — master `d0a0bf68` · 마이그 1 · 카톡 수집기 1.1.1 · B2B 메모 · 대시보드 마감환율 · 명세서 기입 전 칸 더하기 (jin «그대로 두고 배포해줘»)

- run 45746698827 잡 5개 success · 3사 서버 `d0a0bf68` · 3사 `2026_11_26_000001_add_b2b_memo_to_buyers` Ran · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,129 통과(건너뜀 1). cherry-pick 5커밋(코드 4 + 업무 가이드 1).
- **카톡 수집기 1.1.1**(`59354c55`) — 대화 목록을 클릭하지 않고 SetFocus 로 커서만(김다정 PC 이모티콘 눌림 → 카톡 로그아웃 2회) · 방 열기 Enter 는 메인 창 검색칸 확인 뒤에만. **배포 전에** 3사 `public/downloads/KakaoAgent.exe` 교체(md5 a39a9bd8… 일치, 옛 파일 `KakaoAgent.exe.1.1.0.bak`) · 3사 `.env` 에 KAKAO_AGENT_VERSION 없음(코드 1.1.1 이 쓰임).
- **B2B 메모**(`0bbdff70`) — `buyers.b2b_memo` · 바이어 창 B2B 칸(관리 이상) · B2B 파트너스 화면에 「B2B 메모」 열.
- **대시보드 마감환율**(`40a1cddf`) — 실시간 환율 아래 「○월 ○일 마감환율」(송금받을때·매매기준율, `closingBefore`) · [받아오기] 재무 이상. 운영 실측: 전날 마감은 매일 09:00 수집에 들어온다(00:30 엔 아직 없음).
- **명세서 기입 전 칸 더하기**(`a8b1e52c`) — 탁송비·면허비·캐리비도 기존 금액에 더함(보험료만이던 것을 넓힘, 앞으로 올리는 것만), 같은 파일 두 번 차단 전 칸. 선적요청 「면허비 n/1」(성지)은 덮어쓰기 그대로(jin).
- 업무 가이드(`d0a0bf68`) — 새 씬 `b2b-partner-memo` · `exchange-rate-closing`, `secondary-settlement` 명세서 기입 그림·표 「더함」. Notion 카드·재무 가이드·돈 ④ §5 = dev `6b7e3e38`(야간 배치 발행).
- 배포 뒤 할 일(jin): 각 PC 카톡 수집기 「다시 연결」(김다정 PC 부터) — 로그아웃 재발 여부 확인.

## 2026-11-24 (4) — master `a66125e2` · 마이그 1 · 은행 서류(전신문 → 송금인 → 은행용 Proforma → 은행 메일) (jin «배포진행해줘»)

- run 45400765779 잡 5개 success · 3사 서버 `a66125e2` · /login 200(heysellcar · heymancar · karaba-erp) · ssancarerp `2026_11_25_000001_create_bank_remittances` Ran(나머지 두 회사는 배포 잡 migrate 성공 — SSH 연속 접속 차단을 피해 직접 확인 안 함). 로컬 전체 4,124 통과(건너뜀 1) · master 상태 관련 30 통과. cherry-pick 3커밋.
- **은행 서류 모달**(`f397fa0c`) — 차 창 서류탭 「은행」 [은행 서류] · 목록 체크 [은행 서류 일괄](같은 바이어·통화, 30대). 전신문(TIF·PDF·그림)에서 송금인 이름을 읽어 기본정보 송금인 Name 에 덮어쓰고, Name(E5)만 송금인인 은행용 Proforma 를 만들어 은행 담당자에게 메일(전신문 + PI 첨부). 권한 = 재무 + 관리 이상. 표 `bank_remittances` + 피벗.
- **수정분**(`8badfae4`, jin 로컬 시험 뒤) — ①이름은 3쪽에서만(1쪽 요약표 앞글자 대조 제거 — 팩스라 모델이 그 칸을 엉뚱하게 읽어 이름은 맞는데 「실패」로 떴다) ②브라우저가 TIF 쪽을 PNG 로 ③읽는 중 가림막 ④쪽 그림 보기 창(넘기기·휠/클릭 확대) ⑤받는 사람 = 기능설정 목록(은행·이름·메일) 드롭박스, 목록 밖 주소 거절 ⑥파일 [⬇ 내려받기] 버튼. settings.type 은 enum 이라 'json' 대신 'string'(로컬 MySQL 저장 실패로 발견, §8 #36).
- **서류탭 ×**(`d726f31c`, jin «계속 쌓인다») — 그 차에서만 뗌, 마지막 차면 기록 + S3 파일 2개 삭제, 감사로그 「은행 서류 삭제」. 업무 가이드 새 씬 `bank-documents`(연습용 가짜 전신문으로 촬영). 화면 예시·테스트의 실제 송금인 이름을 가짜로 교체.
- Notion 카드·재무 가이드 절 = dev `bd66b325`(야간 배치 발행).
- 배포 뒤 할 일(jin): 3사 기능설정 「은행 서류 받는 사람」 목록 입력(비면 메일만 못 보냄). S3 3년 자동 삭제 규칙에 `bank-remittances/` 가 드는지 AWS 콘솔 확인(메모리 project_s3_document_retention).
- ⚠️ 공개 레포 — `f397fa0c` 테스트 파일에 실제 송금인 이름 3개가 남은 채 push 됨(지금 파일엔 없음). 레포 비공개 전환 여부 = jin 결정 대기.

## 2026-11-24 (3) — master `84811074` · 마이그 1 · board 클레임 묶음 수신 (jin «업무가이드 맞추고, 배포해줘»)

- run 45346101614 잡 5개 success · 3사 서버 `84811074` · 3사 `2026_11_24_000001_add_board_bundle_id_to_vehicle_claims` Ran · /login 200(heysellcar · heymancar · karaba-erp). 로컬 전체 4,115 통과(건너뜀 1) · master 상태 관련 51 통과. cherry-pick 2커밋(코드 1 + 업무 가이드 1).
- **클레임 묶음**(`9bb4428f`, board-portal-api.md §20) — `POST /api/internal/board/claims/bundle`: 같은 바이어 N건, 전부 받거나 전부 거절. 행마다 `vehicle_claims.board_bundle_id`(묶음 표·합계 저장 없음). 단건으로 먼저 받은 같은 회차는 연결. 묶음 단위 = 바이어(판매 영업 섞여도 됨 — jin).
- **이미 쓴 클레임 보호**(jin «같이 넣어서») — 판매탭 「클레임 사용」으로 쓴 클레임의 새 회차는 단건·묶음 모두 409 `used`. board 도 ERP 로 보낸 클레임의 재결재를 잠근다(board 몫).
- 바이어 「클레임」 탭: 묶음 머리 줄(묶음 N대 · 묶음 id · 합계) → 눌러 차량별. jin 이 로컬 board 에서 3대(USD 750) 보내 확인.
- 업무 가이드(`e4220a21`) 「바이어 클레임」 그림 01 · 문장 2곳. Notion 원본 한 줄 · 씬 점검(묶음 줄 빼고 셈)은 dev `5ad61893`.
- 배포 순서: ERP 3사 완료 → board 배포는 board 세션(통지함).

## 2026-11-24 (2) — master `eb655991` · 마이그 0 · 일괄 필증 업로드 매칭 · 차량관리 입금금액 · 적립금 사용 합 (jin «업무 가이드 변경해 주고 배포해 줘»)

- run 45330404704 잡 5개 success · 3사 서버 `eb655991` · /login 200. 로컬 전체 4,112 통과(건너뜀 1) · master 상태 관련 73 통과. cherry-pick 3커밋(코드 2 + 업무 가이드 1).
- **일괄 필증 업로드 = 맞는 차에만**(`ea6772db`, jin «매칭되면 업로드, 안 되면 업로드 안 되는 게 맞다») — 필증에 그 차가 있고 면장금액이 같을 때만 파일을 붙인다(신고번호는 빈 차에만). 다름·필증에 없음·비교 못 함은 건너뛰고 완료 뒤 차량번호·사유. 미리보기 상자에서 [필증 금액으로 고치기](필증을 다시 읽어 그 차 금액, 면장금액은 회계 칸이라 관리 이상·영업만 · 2차 마감 잠금 그대로) · [이번 업로드에서 빼기]. 그림·스캔은 종전대로 올림. 판정 단일 출처 `BulkVehicleDocumentService::declarationCheck`.
- **차량관리 요약 카드**(`84a137f1`, 재무팀 요청) — 순서 = 총 차량 | 판매총액 · 입금금액 · 미수금 · 적립금 사용 | 운임비 · 운임비 USD | 매입 미지급 · 발송비. 입금금액 = 차마다 판매총액 − 미수 캐시(과입금은 받은 만큼, 적립금 포함 → 판매총액 = 입금 + 미수). 운영 대조(ssancarerp 판매 차 5,800대, 읽기 전용): 새 계산 = accessor = 받은 돈 직접 합, 어긋남 0대. 44475-26-111751X 4대: 판매 EUR 27,098 · 입금 13,590 · 미수 13,508.
- 업무 가이드(`c91c3e27`): 「선적일·ETA·번호 일괄 기입」 필증 문장·그림 03 · 「목록 화면」 ③ 요약 카드 단락·그림 06. Notion 사내 가이드 원본 한 줄(dev `e0b280cb`, 야간 배치 발행).
- 작업 방식(jin 11-24): 업무 가이드는 로컬 시험이 끝난 뒤 배포 직전에 한 번에.
- 배포 뒤: jin «서버에서 다 확인했대» — ssancarerp 실무자가 운영 화면에서 확인 완료(11-24).

## 2026-11-24 — master `46bf3063` · 마이그 0 · board 바이어 지정 · 수출신고필증 읽기 · 매도비 딜러알림 · 줄 버튼 · 끌어다 놓기 (jin «배포해줘»)

- run 45320728960 잡 5개 success · 3사 서버 `46bf3063` · /login 200 · 3사 `vendor/smalot/pdfparser` 설치 확인(배포 `composer install`). 로컬 전체 4,109 통과(건너뜀 1) · master 상태 관련 189 통과. cherry-pick 6커밋.
- **board 바이어 지정**(`ff9f7468`) — `POST /api/internal/board/vehicles/{id}/assign-buyer`(board-portal-api.md §19). 재고매입 차에 바이어·판매 6칸·판매일(받은 날) → 일반재고에서 선적전 재고로. 락 = 구매확정과 같게 ERP 가 직접 판정(락이면 §17 승인 대수 있어야, 통과 시 1대 차감). 배포 뒤 board 세션에 통지.
- **수출신고필증 읽기**(`7a097f2d`) — 관세법인 전자 필증 PDF 에서 신고번호·차별 금액(차대번호 줄 다음 「수량 단가 금액」)을 읽는다(`ExportDeclarationReader`, 라이브러리 `smalot/pdfparser` 추가). 수출 탭: 신고번호 자동 기입 · 면장금액은 고치지 않고 일치/다름 상자 · 차대번호가 필증에 없으면 「다른 차의 필증」(번호 안 넣음). 서류 일괄 업로드: 저장 전 차별 대조 · 빈 신고번호만 채움. 운영 실측(ssancarerp 최근 30장): 신고번호 30/30 · 금액 30/30 · 26 일치(4 = 그날 면장 재발행 차). B/L·체크빌은 선사마다 양식이 달라 제외, 이체확인증·말소증은 그림.
- **매도비 딜러알림**(`81b7891b`) + **줄 버튼**(`2ee8b254`) — 계약금·매도비·잔금 확정 줄마다 [📨 딜러알림], 지급 칸 옆 버튼 제거. 그 줄 금액을 보낸다. 매도비 = 같은 딜러 번호·같은 템플릿(「구분: 매도비」, 재승인 없음), 계좌 = 매도비 계좌(없으면 매입처 계좌).
- **끌어다 놓기**(`89a892df`·`a18d6722`) — 파일을 끌고 들어오면 업로드 칸·전신문 버튼이 커지고, 칸 밖 낙하는 막는다(PDF 가 열려 화면을 떠나던 것).
- 업무 가이드: 수출 탭 · 선적일·ETA·번호 일괄 기입 · 매입 지급 글·그림 · board 매입 확정 알아 둘 것.
- 전체 테스트 시간 11~13분(평소 기록 3~4분보다 길다) — 원인 미확정. 도는 중에 화면 파일을 고치면 병렬 캐시가 깨져 헛실패(오류 3)가 났다 — 끝날 때까지 손대지 않는다.

## 2026-11-23 (2) — master `51064e0c` · 마이그 0 · 컨테이너 접두어 교체에 맨 앞 `#` 허용 (jin «(가)로 하자» · «배포해줘»)

- run 45124892269 잡 5개 success · 3사 서버 `51064e0c` · /login 200. 로컬 전체 4,094 통과(건너뜀 1). cherry-pick 1커밋(`a9c31085`).
- **계기** — ssancarerp 에서 `#6.12_H RORO` 로 검색한 49대의 컨테이너 접두어를 일괄 창에서 바꾸려는데 「바꿀 접두어」 드롭다운이 비어 있었다. 접두어 모양이 숫자로 시작하는 것(`6.12_H`)만 인정해서 `#6.12_H` 가 접두어 없는 차로 잡혔다. 배포 전 실측(읽기 전용): `#` 으로 시작하는 표기는 이 49대·한 종류뿐.
- **바뀐 것** — 맨 앞 `#` 하나만 추가로 인정(`BulkVehicleShippingDateService::PREFIX_SHAPE`). 다른 특수문자·한글 약칭은 종전대로 접두어가 아니다(jin 이 (가) `#` 만 · (나) 특수문자+한글 · (다) 모양 검사 폐지 중 (가)를 골랐다). 업무 가이드 「선적일·ETA·번호 일괄 기입」에 한 문장.
- 전체 테스트가 13분 30초 걸렸다(같은 날 오전 6분 22초). 원인 미확정 — 같은 PC 에서 board 세션 테스트가 도는 것을 직후에 봤다(추정).

## 2026-11-23 — master `d1c73e21` · 마이그 0 · 전부 취소된 적립금 내역만 남은 바이어 삭제 허용 (jin «배포해줘»)

- run 45102984172 잡 5개 success · 3사 서버 `d1c73e21` · /login 200. 로컬 전체 4,094 통과(건너뜀 1). cherry-pick 2커밋(`24d13dd8` 관제 교훈 목록이 새 보관 파일도 읽게 — 동작 변화 없음 · `f6cea866` 바이어 삭제 가드).
- **바이어 삭제 가드** — 적립금 줄은 지울 수 없어서(취소 = 반대 줄 추가) 엉뚱한 바이어에 넣었다가 바로 취소해도 2줄이 남고, 가드가 줄 수만 세어 그 바이어를 영영 못 지웠다. 이제 「모든 줄이 취소 줄이거나 취소된 원거래 · 통화별 합 0 · 차량에 묶인 줄 없음」이면 적립금이 삭제를 막지 않는다(`BuyerRebindService::blockingSavingsCount`). 실제로 적립하고 쓴 이력은 잔액이 0 이어도 종전대로 막는다. 줄은 지우지 않는다(바이어만 휴지통, 감사로그 유지).
- 계기 = ssancarerp #61 「Gazment Hysa(Hysa Jugers)」 — 10-15 264 EUR 적립 1분 뒤 취소, 차량 0대. 같은 돈은 #391 「HYSA」에 제대로 들어가 있다. 배포 전 실측(ssancarerp, 읽기 전용): 적립금 내역이 있는 살아 있는 바이어 184명 · 잔액 0 인 바이어 53명 · 새 조건에 해당 1명(#61). heymanerp·karabaerp 는 세지 않았다.
- 배포 뒤: jin 이 화면에서 #61 삭제 확인.
- Notion: 챗봇 카드 「바이어 삭제가 안 돼」 답변에 한 문장 추가(불일치 1건 — 야간 배치가 발행).

## 2026-11-22 (5) — master `6316d8e9` · 마이그 0 · 돈·역할 규칙 답 7가지 + 로그 화면 (jin «좋아. 배포해줘»)

- run 45023715037 잡 5개 success · 3사 서버 `6316d8e9` · /login 200 · 배포 뒤 nginx 5xx 0 · laravel.log 새 오류 0. 로컬 전체 4,092 통과(건너뜀 1) · master 상태 전체 4,088 통과(건너뜀 7 = dev 전용 테스트). cherry-pick 6커밋.
- **돈 규칙(문서 대조 질문에 jin 이 답한 것)** — 2차 마감 권한에 업무관리자 포함 · 최고관리자의 직접 지급 전환에도 미수 보류 검사(게이트 예외 건은 통과) · 시스템관리자 대행 결재는 그 단계만 넘긴다(구: 즉시 최종 승인) · 월정산 카드·승인 링크·엑셀의 회사 순이익에 「정산 지급 대상 아님」 계정(자매 회사) 마진을 표시할 때 더한다(월결산 알림톡과 같은 숫자).
- **역할** — 담당자(Salesman) 연결이 없는 영업 계정은 목록·엑셀·편집이 전부 닫힌다(배포 전 실측 3사 0명) · 딜러 수동 알림톡 3종(말소등록증·세금계산서·입금완료) 버튼은 그 차를 볼 수 있으면 누구나 · 담당자 현금흐름 화면은 업무관리자 이상 + 담당 영업이 맞는 관리.
- **로그 화면** — 감사로그 드롭박스 4개(사용자·액션·대상·컬럼)를 콤보로([조회]·Enter 때 적용) · 구역 칩 10개(`App\Support\AuditArea` — 무엇이 바뀌었나로 묶는다, 건수 10분 기억) · 차량 수정 창 「이 차 변경 기록 ↗」 · 영문으로 뜨던 대상·액션·컬럼·서류 종류 한글화 · 업무 가이드 「감사 로그 — 변경 기록 찾기」(32번째).
- 운영 실측(배포 뒤, 읽기 전용): ssancarerp 감사로그 116,734건 — 구역 건수 집계 0.2초 · 구역 조회 0.2초 · 칩 숫자와 조회 건수 일치.
- 푸시 전에 잡은 것: 새 가드 `AuditAreaTest` 가 master 에서만 실패(`dev_user_switch` 이름표는 dev 전용) → 테스트를 고쳐 같이 올림. master 상태에서 한 번 돌려 보지 않았으면 게이트에서 막혔다.
- Notion: 가이드 소스 대조 불일치 2건(오늘 추가한 문장) → Codex 「Notion 반영해줘」. 씬 점검 `audit-log`(11단계) 추가 — 영어로 남은 이름 찾기.

## 2026-11-22 (4) — master `956e8f2a` · 마이그 0 · 관제센터 Notion 줄 이름 (jin «추천1. 진행해주고»)

- run 45004761351 잡 5개 success · 3사 서버 `956e8f2a` · /login 200. cherry-pick 1커밋(표시 이름만 — 「Notion 가이드 대조·발행 + 개발 현황판 3곳」). 판정(현황판 오류·pull 실패 포함)은 회사 PC 야간 배치 쪽에서 같은 날 바꿨다.

## 2026-11-22 (3) — master `3e15ee8b` · 마이그 0 · 공용 부품 (jin «배포해줘 … 배포 뒤에 점검 꼼꼼히»)

- run 45003258870 잡 5개 success · 3사 서버 `3e15ee8b` · /login 200 · 배포 뒤 nginx 5xx 0 · laravel.log 새 오류 0. 로컬 전체 4,072 통과(건너뜀 1) · 씬 점검 31/31. cherry-pick 17커밋.
- **찾기** — 검색칸·필터칩 공용(`ListSearch`·`ListFilters`·`<x-erp.search-bar>`·`<x-erp.filter-chips>`) · 필터 줄의 고르는 칸은 [조회]·Enter 때 걸린다 · 담당자·바이어 칸은 치면서 고르는 콤보(차량관리 담당자 필터 포함, 차량관리는 고르는 즉시) · 사이드 창 폭 820px · 칩 모양 통일 · 사내직원 「퇴사」 칩.
- **정렬** — 바이어·컨사이니·사내직원·정산·재무처리에 머리글 정렬(`StackedHeaderSort::applySortSpec`). 금액 칸은 첫 클릭에 큰 것부터 · 진행상태·정산 상태는 업무 순서 · 담당자·바이어는 이름순(차량관리 포함). 정산 계산 칸 5개(입금률·총마진·마진율·정산액·실지급액, 걸린 정산 1,000건까지)와 바이어 적립금(통화별로 묶고 금액순)도 정렬.
- 정산 엑셀이 화면 칩(내수·귀속월 이동·예외 처리만)을 따른다 · 업무 가이드 「목록 화면 — 찾기·조회·정렬」(31번째).
- 운영 실측(배포 뒤, 읽기 전용): 새 정렬 식 90개 3사 MySQL 에서 오류 0 · ssancarerp 정산 가장 큰 달 603건 계산 정렬 0.49초(42MB) · 차량 5,819대 진행상태 정렬 0.01초.
- 실무 안내: 재고·채권·정산·바이어·컨사이니에서 고른 뒤 [조회]를 눌러야 목록이 바뀐다 · 편집 창 담당자 「미지정」은 ×로 비우고 저장 · 금액 머리글은 처음에 큰 금액부터.

## 2026-11-22 (2) — master `1de45871` · 마이그 0 · 보안 4건 (jin «1. 배포해. 2. 진행해»)

- run 44983045812 잡 5개 success · 3사 서버 `1de45871` · /login 200. 로컬 전체 4,048 통과(건너뜀 1). cherry-pick 1커밋.
- **① NICE 게이트웨이 토큰 검사 + IP별 분당 60회** — `POST /provide/api/nice-lookup` 이 인증 없이 열려 있었다. `X-SSANCAR-API-KEY` 를 검사(틀리면 401, NICE 미호출). 3사 NICE_PROVIDE_TOKEN 지문 동일(값은 안 봄) → 서버 설정 변경 없음. 배포 뒤 토큰 없는 호출 401 확인 · 게이트웨이 config 지문 = 3사 지문. ⚠️ 정상 조회는 jin·실무자가 3사에서 한 번씩 눌러 확인(나는 조회 버튼을 안 누른다).
- **② fail2ban 3사 설치**(1.0.2, sshd 감옥만 · 실패 5회/10분 → 1시간 · systemd 백엔드). 허용 목록 = 3사 서버 IP · 내부망(172.26/16 · 10.6.0/24) · Tailscale(100.64/10) · 작업 PC(39.118.236.191). 설정 `/etc/fail2ban/jail.local`. `NEEDRESTART_MODE=l` 로 설치해 다른 서비스 재시작 없음. nginx 스캔 감옥은 안 켰다(ssancarerp 접근 로그가 자체 형식이라 기본 필터가 안 맞는다 — 필요하면 따로).
- **③ 보안 헤더 3사** — `/etc/nginx/snippets/security-headers.conf`(X-Frame-Options SAMEORIGIN · nosniff · Referrer-Policy · HSTS 1년)를 ERP 서버 블록에 include. karabaerp 는 기존 두 줄을 같은 묶음으로 교체. 백업 `/etc/nginx/{ssancar-erp|car-erp}.bak-20261122`. `nginx -t` → reload → 헤더 4개·/login 200 확인. board 사이트 블록은 안 건드렸다.
- **④ SESSION_SECURE_COOKIE=true** ssancarerp·karabaerp `.env`(heymanerp 는 원래 있음) + `config:cache`. 백업 `.env.bak-20261122`. 쿠키에 `secure` 확인(3사).
- 되돌리기: ③ 백업 복사 + reload / ④ `.env` 줄 삭제 + config:cache / ② `systemctl disable --now fail2ban`.

## 2026-11-22 — master `e488386e` · 마이그 1 (jin «배포할 거 빨리 수정 완료해서 배포하고»)

- run 44979128629 잡 5개 success · 3사 서버 `e488386e` · /login 200 · 마이그 `2026_11_20_000002_add_reanchored_from_to_settlements` Ran(3사). 로컬 전체 4,046 통과(건너뜀 1). cherry-pick 4커밋.
- 문서 용량 줄이기(돈 편 코드 대조)에서 나온 구멍을 막았다 — 결정표 = `docs/design/md-trim/README.md`.
- **2차 마감 뒤 돈은 회계 재조정으로만** — 지급된 정산은 상태를 내릴 수 없다 · 2차 마감 정산은 드로어에서 비고만 저장 · 마감 차의 확정 매입 지급 줄(계약금·매도비 칸 포함)과 거울 없는 확정 판매 입금 줄은 회계 재조정 뒤에만 수정·삭제(무변경 저장·새 줄·비고는 그대로) · 재조정 토큰은 패널 저장 한 번으로 끝난다. 배포 전 4주 실측: 마감 뒤 확정 줄 수정 ssancarerp 2건, 나머지 0.
- **보류가 풀린 정산의 귀속월 자동 이동** — 미수 보류 정산이 그 달 월정산 마감 뒤 완납되면 열린 달로 옮기고 정산관리에 「○월에서 이동」 뱃지. 입금·회수 줄 저장 때 즉시 + 매일 05:20 `settlements:reanchor-closed-month --apply`. 지급 제외 계정·퇴사 배치 몫은 안 옮긴다. 배포 직후 dry-run 3사 0건(ssancarerp 이원호 23나1230 은 아직 미수 200).
- **월결산 알림톡은 미수로 보류 중인 정산을 세지 않는다** · **월정산 카드·승인 링크·엑셀의 회사 순이익에 같은 달 퇴사 정산의 회사 몫을 합친다**(ssancarerp 10월 +319,152원) · 월정산 엑셀 회사 순이익에 환차손익(회사) 포함(환차 제외를 켜기 전이라 지금은 0).
- 차량 패널 저장 직후 「다른 창이 먼저 저장」 오인 수정 — 패널(섬) 저장과 30초 tick(루트)이 동시에 나갈 수 있었다.
- 업무 가이드 글 갱신(회계 재조정·2차 정산·월정산) — 스크린샷은 미갱신. Notion 가이드 문장은 dev 에 반영(발행은 Codex).
- 미결: 월결산 알림톡 결재 뒤 변경분 재발송 안 함(jin «그대로 둬») · 매입취소 손실 한도·제출 모달 지급추가분 표시는 그대로.

## 2026-11-20 (3) — master `b35073c9` · 마이그 0 (jin «배포해줘. 정리는 내일 아침 6시에 맡기자»)

- run 44691888797 잡 5개 success · 3사 서버 `b35073c9` · /login 200. 로컬 전체 4,025 통과(건너뜀 1). cherry-pick 2커밋.
- **일이 끝난 알림은 저절로 사라진다**(`TaskAlarm::resolveSettled`) — 새 차 도착: 매입 지급 줄이 확정되면 즉시 / 「매입중」을 벗어났고 3일 넘게 떠 있었으면 · 선적요청: 반입지 또는 선적일 · B/L 요청: B/L 파일 · 통관서류 알람: 통관 체크 또는 도착일 30일 경과 · 삭제된 차의 알림. 차량·매입 지급 저장 직후(그 차만) + 매일 06:00 `alarms:scan`(전체, 생성 게이트와 무관).
- 배포 전 실측 ssancarerp 안 읽음 315건(선적요청 160 · 새 차 도착 103 · 통관서류 52) → **11-21 06:00 점검에서 292건 정리 예정**, 남는 것 23건. heymanerp·karabaerp 는 쌓인 것 0. 대상 아님 = 선적 변경요청 · board 입금요청 · 판매가 수정 알림.
- 가드 추가: board 가 판매가를 고쳐 다시 보내도(amounts_overwrite) 판매가·환율 수정 알림이 뜬다(누가 = 연동).

## 2026-11-20 (2) — master `8d3cedb8` · 마이그 1 (jin «좋아. 배포해줘»)

- run 44685712850 잡 5개 success · 3사 서버 `8d3cedb8` · /login 200 · 마이그 `2026_11_20_000001_add_claim_usage` Ran(3사). 로컬 전체 4,019 통과(건너뜀 1). cherry-pick 5커밋.
- **클레임 사용** — 인정된 클레임만큼 바이어가 다음 차 대금을 덜 보냈을 때 그 차 미수를 턴다. 판매탭 「클레임 누적금 / 클레임 사용」(이 차에 쓴 합계) → 채권관리에 상계 줄(「클레임」 뱃지) 자동. 누적금·그 차의 남은 미수까지만, 오래된 클레임부터, 같은 통화만, 0 으로 저장하면 되돌림. 회사 부담(마진·지급·회사이익 무변경). 마감된 차도 미수가 있으면 가능. 설계 `docs/design/claim-management.md` §11.
- **바이어 목록 「클레임 N건」 뱃지 + 같은 모양 필터칩**(인정됐고 쓸 돈이 남은 건수, 다 쓰면 사라짐). 배포 시점 운영 클레임 = ssancarerp 1건(EUR 400)뿐.
- **채권관리 → 차량 판매탭 다리**(「차량 판매탭 열기 →」, `?openVehicle=ID&openTab=sale`). 클레임 줄은 채권관리에서 못 고치고 「판매탭에서 수정 →」.
- 판매탭 입금 칸 순서 정리: 윗줄 송금수수료·누적 적립금·클레임 누적금 / 아랫줄 적립금 적립·적립금 사용·클레임 사용.
- 바이어 「클레임」 탭: 잘린 사유에 마우스를 올리면 전문.
- 업무 가이드: 「클레임 기록 보기 · 클레임 사용」 씬 개편(그림 3장 추가).

## 2026-11-20 — master `a85bfc86` · 마이그 1 (jin «배포해줘»)

- run 44669091866 잡 5개 success · 3사 서버 `a85bfc86` · /login 200 · 마이그 `2026_11_19_000001_make_approval_requester_nullable` Ran(3사) · 서명 없는 `GET /api/internal/board/general-stock-cap` 401(3사). 로컬 전체 4,006 통과(건너뜀 1). cherry-pick 12커밋.
- **board 발 매입 락 해제 요청 → 승인큐**(11-19 구현분) — 락 걸린 바이어로 「N대 더 등록」 요청 → 관리 이상이 승인큐에서 대수를 줄여 승인 → 등록마다 1대 차감·7일. board 쪽 요청 취소. 알림 벨 「승인 대기」 구역(결정할 때까지 남음, 벨 세로 80vh). 규격 `board-portal-api.md` §17.
- **재고 화면** — 금액 카드 4칸(재고 총금액·지급대기·일반재고·선적전, 매입가 합·억원 단위) · 담당자 칩은 이름만(누르면 카드도 그 담당자 것) · 「3개월 경과」 필터칩(행 뱃지와 같은 모양).
- **일반재고 기준 변경** — 판매가 없음 → **바이어 미정 + 판매가 없음**. 바이어만 지정된 차는 선적전 재고로(배포 전 실측 ssancarerp 14대 3.12억 · heymanerp 7대 0.68억 이동). 대시보드 일반재고 숫자·board `/inventory` general/pre_ship 도 같이 바뀐다.
- **일반재고 인원당 상한 2억** — 담당자 일반재고 합 + 이번 매입가 > 2억이면 purchase-sync 가 409 `general_stock_cap_exceeded`(차량 미생성) + board 사전 조회 `GET /general-stock-cap`. 지급 전 차는 안 센다 · ERP 직접 등록은 대상 아님. 배포 시점 최대 = 무사백 0.47억(막히는 사람 없음). 규격 §18.
- 상단바 언어 전환 버튼 폰 대응(KO/EN · 줄바꿈 금지).
- 업무 가이드: 재고관리 씬 개편(그림 3장 새로 + 1장 추가) · 새 씬 「board 매입 락 해제 요청 승인」(30번째) · board 매입 확정 씬에 2억 한도.
- board 는 같은 날 dev 준비 완료(요청·취소·사전 차단) — ERP 배포 통지함, board 배포는 board 세션.

## 2026-11-19 (2) — master `bb00489e` · 마이그 0 (jin «테스트 진행해주고 이상없음 배포해줘»)

- run 44464263441 잡 5개 success · 3사 서버 `bb00489e` · /login 200. 로컬 전체 3,977 통과(건너뜀 1).
- 사진 크게 보기 창에서 Ctrl+휠 = 사진만 확대(1~5배, 마우스 지점 기준) · 끌어서 이동 · 더블클릭 원복 · 넘기기·닫기·ESC 는 확대 해제. 종전엔 브라우저 전체 확대로 넘어가 뒤쪽 ERP 가 커졌다.
- 관제 루틴 목록에서 board 「업무일지 마감 알림」 삭제(dev `8e1b88a8` 대기분).

## 2026-11-19 — 서버 작업(코드 배포 아님) · 3사 재부팅 (jin «지금 점심시간이야»·«ssancarerp 지금해»)

- 🖥️ **3사 재부팅 — 커널 보안 패치 적용**(전부 「재부팅 필요」였다: karaba 22주·heyman 8주·ssancar 8주). 12:44 karabaerp(6.17→7.0.0-1017) → 12:45 heymanerp → 12:47 ssancarerp(7.0.0-1012→1017). 끊김 각 약 30초. 재부팅 뒤 nginx·php8.4-fpm·mysql·supervisor 워커·cron·tailscale·wg-carmodoo 터널 자동 기동, 실패 서비스 0, 아침 점검 3사 🟢, /login 200(heymanboard·ssancarboard 포함), NICE 접속 정상.
- 🛡️ **NICE 조회 불통 11-18 16:28~11-19 10:17** — NICE 가 해외 IP(AWS 대역)를 차단. 54.116.7.83 화이트리스트 등록으로 해소. 우리 쪽 변경 없음.
- 남은 서버 작업(주말, 건별 승인): fail2ban · 보안 헤더(ssancar·heyman) · SESSION_SECURE_COOKIE(ssancar·karaba). 보류: .env 권한·ufw·비번 정책·2FA. 정본 = 메모리 `project_security_checklist_2026_11_19`.

## 2026-11-18 (3) — master `9f6490a6` · 마이그 0 (jin «배포해줘»)

- **차량관리 「🆕 바이어지정 (N)」** — 「바이어 미정」이었다가 최근 5일 안에 바이어가 정해진 차(감사로그 buyer_undecided 1→0, `Vehicle::scopeBuyerAssignedRecently`). 배포 전 실측 ssancarerp 8대.
- **업무 대시보드 수출통관 「이번 주 배」** 선적·ETA 항목 → 차량관리 `?ids=` (대시보드가 센 id 그대로 — 선박명 LIKE·취소 차 섞임 방지).
- **판매가·환율 수정 알림** — 판매가 있던 차의 판매가·TAX D/C·커미션·판매환율이 실제로 바뀌면 알림함·벨(`TaskAlarm::TYPE_PRICE_CHANGED`, target_role 「관리직」). 처음 기입·1 미만·운임비 제외, 같은 차는 한 줄에 쌓임, [확인] = 해소(공용 — jin «불만 나오면 그때»). 받는 사람 = 영업 외 전체 → **재무에게 알림 메뉴가 새로 보인다**(통관 알람·ETA 보정은 안 보임). 예상 월 ssancar ~64·heyman ~17·karaba ~5(판매가만 기준).
- 잡 5개 success · 3사 `9f6490a6` · `/login` 200. 로컬 전체 3,976 통과.

## 2026-11-18 (2) — master `b535ad1a` · 마이그 0 (jin «배포해줘»)

- **차량 편집 머리 차대번호 옆 연료 뱃지** — 하이브리드(…) 초록 · 전기 파랑, 경유·휘발유·빈칸은 안 띄움(NICE 원문 그대로). 실측 ssancarerp 하이브리드 59·전기 5 / heymanerp 22 / karabaerp 9. 연료종류 빈 차(ssancarerp 4,046)는 기본정보 탭에서 넣어야 뜬다.
- 잡 5개 success · 3사 `b535ad1a` · `/login` 200.

## 2026-11-18 — master `272b5ee0` · 마이그 0 (jin «배포해줘», 업무시간)

- **수출 진입 게이트가 방금 입력한 환율·통화를 본다** — ssancarerp 214나4709·09나3647·02도2613: 선적일 일괄로 게이트가 선 외화 차에 판매가·환율을 한 번에 넣자 「환율 미입력 외화」로 막힘(previewVehicle 이 DB 환율 0 을 봤다). 실제 사유는 입금률 60% — 우회 승인은 어차피 필요했고 저장값은 정상.
- **선적일·ETA·VSL 일괄 모달 「수출 정보 묶음 (빈칸만 채움)」** — 반입지·포워딩사·선적항·선적방법·인코텀즈·도착항·컨사이니. 한 바이어일 때만 · 이미 값 있는 칸 보존 · 기본값 = 그 바이어 최다 조합 · 컨사이니 1명이면 자동. 실측 ssancarerp 알바니아 RORO 1,287대 중 같은 조합 98.9%. 대기 허용 항로는 입금률 건너뜀, 말소·컨사이니 게이트는 그대로.
- 감사줄 칸 목록 varchar(60) 초과(MySQL 1406, 로컬 확인 때 발견) → 묶음 칸은 `export_route`(「수출 정보 묶음」)로 접음.
- 잡 5개 success · 3사 `272b5ee0` · `/login` 200. 로컬 전체 3,963 통과. 가이드·카드는 dev(`43df9e6d`, Codex 발행 대기).

## 2026-11-17 (2) — master `11a01c8e` · 마이그 2 (jin «배포해줘», 15:49 업무시간)

- **차명칸 셀에 맞춤** — 3사 × 통관 SET Ver.1·2 등록증 E5 · 말소증 E7(9파일 18칸).
- **일별 환율 = 네이버 날짜별 확정값** + 매매기준율(base_rate, 마이그 1). 00:30·09:00 수집, 아침 점검 임계 5일. 🖥️ 3사 `exchange:snapshot-daily --pages=9 --prune` 적용 — 445행 갱신(7/7~, xlsx 이력 4일과 사실상 같은 값)·비영업일 naver 행 210 삭제. karaba `health_check_exchange_days` 2→5(같은 날 낮).
- **정산 환차 제외 · 판매잔금 환율 자동 기록 · 환차손익(회사)** — 기능설정 3칸, 3사 모두 **비어 있음(꺼짐) 확인**. `settlements.fx_excluded` 박제(마이그 1, 기존 제출·지급·마감분 false 백필), `final_payments.rate_source_date·rate_kind`.
- **관제센터 SKILLS 칸** 세션별 네 묶음 · **바이어 적립금 내역** 전체 + 월별 접기 + 한 건 한 줄(누르면 상세).
- 잡 5개 success · 3사 `11a01c8e` · `/login` 200. dev 로컬 전체 3,951 통과(+ 이후 관련 테스트). cherry-pick 8개, 가이드·기록 커밋 제외.

## 2026-11-17 — master `9d8cd201` · 마이그 2 (jin «배포해줘. 점심시간이야»)

- **적립금 취소 → 현금 복귀** — 현금→적립금 전환의 두 줄을 `savings_statuses.buyer_cash_fee_id` 로 이어, 적립금 취소가 현금 차감 줄도 지운다. 이미 꼬인 건 `buyer-cash:revert-cancelled-savings --apply` 로 정리: heymanerp R.S.H(10) 2,400 EUR · karabaerp Kushtrim(76) 100 EUR 현금 복귀(실행 전후 잔액 0 → 2,400 / 0 → 100, 적립금 잔액 무변화). 기존 전환 연결 heyman 11/12 · karaba 4/4.
- **양식 TEL·FAX 줄 끝 공백 제거** — 3사 × 통관 SET Ver.1·2·컨테이너/RORO 인보이스 12파일 17곳(받는 쪽에서 빈 줄로 보이던 것).
- **차량 서류 업로드 상한 10MB → 100MB** — 넘으면 고르는 순간 「압축하거나 나눠서」 안내. 🖥️ 서버: 3사 nginx ERP 사이트 `client_max_body_size 50M → 110M`(백업 `.bak-20261117-upload`) · `/etc/php/8.4/fpm/conf.d/99-car-erp-upload.ini`(upload_max_filesize·post_max_size 110M) · `nginx -t`·`php-fpm8.4 -t` 통과 후 reload.
- **바이어별 DP·FD 진행 지정** — `buyers.is_dp·is_fd`, 목록 뱃지(진한 = 바이어 지정 + 차량 대수 · 연한 = 차량만) · DP/FD 필터 버튼 · 판매 탭 어긋남 경고.
- 잡 5개 success · 3사 `9d8cd201` · 마이그 2 Ran · `/login` 200. dev 로컬 전체 3,934 통과. cherry-pick 5개(dev-only `generate-karaba-templates.php` 충돌은 master 상태 유지로 해소).

## 2026-11-16 (4) — master `b4eda6a7` · 마이그 0 (jin «배포해줘», 21시)

- **통관 체크 일괄**(차량관리 액션바 「✓ 통관 체크 일괄」) — 실무 순서 신고서 업로드 → 체크빌 → 통관 체크의 마지막 단계를 파일 없이 여러 대에. 신고서 없는 차 제외 · 체크빌 없는 차 경고만 · 이미 체크 그대로. 감사로그 `bulk_export_cleared`.
- **서류 일괄 업로드의 통관 체크 옵션 = 수출신고서 → 체크빌로 이동**(기본 꺼짐). 신고서 없는 차는 체크빌만 올리고 체크 안 켬(모달에 대수). 수출신고서 업로드는 파일만.
- 잡 5개 success · 3사 `b4eda6a7` · `/login` 200. dev 로컬 전체 3,924 통과. cherry-pick 2개(`2dc1b838`·`74da4a8c`), 가이드 커밋 3개 제외.

## 2026-11-16 (3) — master `0610148a` · 마이그 0 (jin «배포해줘», 저녁)

- **딜러 번호 칸 버그(씬 점검이 처음 찾음)** — 말소 탭 「국내 딜러 알림톡」 칸이 `wire:model.blur` 라 Livewire 4 에서 칸을 벗어나도 서버로 안 가, 11-13 「휴대폰 번호 형식이 아닙니다」 즉시 경고·07-10 하이픈 정리가 화면에서 한 번도 안 돌았다 → `.live.blur`(SKILLS §8 #138). 가드 `LivewireBlurNeedsLiveTest` + `SearchRequiresButtonTest` 에서 `.live.blur/.change/.enter` 제외.
- **관제 「우리 루틴」 board 씬 점검 줄**(`board-scene-check`) — board 러너가 토요일 ERP 점검 뒤 이어서 돌고 직접 기록.
- 잡 5개 success · 3사 `0610148a` · `/login` 200 · 배포 뒤 오류 0. dev 로컬 전체 3,920(가드 1건 수정 뒤 재확인). cherry-pick 3개, 씬 점검·시더·주말 실행기·문서 커밋 제외.

## 2026-11-16 (2) — master `15bdbe4f`·`d03e937e` · 마이그 0 — 선적 임박 배별 한 줄 · 정기 알림 09:00~11:30 나누기 · 관제 우리 루틴 주말 판정

## 2026-11-16 — master `b12c99be` · 마이그 1 (jin «배포해주고, 스크립트도 함께 해줘», 월요일 낮)

- **선적 임박 미수 알림톡 E112 수정** — 11-16 09:00·09:10 ssancarerp 수신자 7명 전원 실패(우회 차 33대 → 1,688자, BizM 1,000자 상한). 차 20대 대신 글자 수로 자르고, 길면 (1/2)·(2/2) 두 통, 그래도 남으면 「외 N건」. 사유 30자. 승인 본문 무변경.
- **board 요청 카드에 영업 메모** — 판매대금확인 등 요청 note 가 알림톡에만 있던 것을 차량 창 카드에 💬 한 줄.
- **아침 점검 board 「되돌린 매물」 = 참고 건수** — board 감사가 `erp_id_deleted_in_erp` 로 따로 센다(board master `b57b845`). 실례 ssancarboard #72 351러7638 / ERP 7612.
- **관제센터 11-16** — 알림톡 실패 종류×원인 · 반복 실패 번호(끝 4자리) · 루틴 마지막 성공·1시간 멈춤 의심 · board 묶음(board `46845c1` routines[]) · 서버 밖 루틴 실기록(GPU PC `ops:mark`·브레인·apt) · 🧑 사람 루틴 3개(주 1회, 수요일부터 주의) · 텔레그램 사본. 마이그 `ops_marks`·`telegram_messages`.
- **회사 GPU PC** — `nightly-investigate.ps1`·`nightly-notion.ps1` 교체(끝에 heymanerp `ops:mark`). 원본 `*.bak-20261116`. 내용 동일·CRLF 차이만 있던 것 확인 후 BOM+CRLF 로 올림, 그 PC 에서 문법 검사 0 오류.
- 잡 5개 success(run 43794615979, headSha `b12c99be`) · 3사 `/login` 200 · 3사 새 테이블 생성 · 관제 7칸 전부 연결. dev 로컬 전체 3,918 통과(건너뜀 1). cherry-pick 5개, docs·scripts 커밋 제외.
- ⚠️ 배포 중 ssancarerp 1건 — 11:58:27 차량관리 컴파일 뷰 없음(userId 10), 같은 파일 11:58:30 생성 = 뷰 캐시 재생성 3초 사이. 12시 이후 5xx 0.
- 확인할 것: 내일 09:01 `erp_shipping_due` 로그(수신자당 2행·전부 sent·1,000자 이하) · 내일 03:30·04:30 GPU PC 야간 2줄이 관제에서 「성공」 · 브레인 10:10 자동 갱신.

## 2026-11-15 (2) — master `819f3b12` · 마이그 0 (jin «배포해줘», 일요일)

- **가이드 씬 4묶음(board 연동, ERP 쪽만)** — board 매입 확정 → 차량 자동 생성 · board 매입잔금·계약금 요청 처리 · board 판매대금확인 요청 · 선적요청 · 클레임 기록 보기(목록 요약 「인정하거나 기각」 → 「클레임 기록 보기」 정정, 인정·기각은 board 몫) · 재고관리 씬에 board 탁송 배차 보관위치 단계. 이로써 가이드 씬 29장 완료.
- 바이어 「클레임」 탭 표의 결과·보상 방식·금액 칸이 좁은 창에서 한 글자씩 쪼개지던 것.
- 잡 5개 success(run 43691408412, headSha `819f3b12`) · 3사 `/login` 200. dev 로컬 전체 3,904 통과(건너뜀 1). cherry-pick 5개, `scripts/scene/`·docs 커밋 제외.

## 2026-11-15 — master `88bfd6e3` · 마이그 0 (jin «배포해줘», 일요일)

- **가이드 씬 3묶음 전부** — 매입취소와 미수 마감 · 적립금 · 바이어 미정으로 되돌리기 · 판매계약서 전자서명 · 서류 발송 EMS·DHL · 서류 만들기 · 선적일·ETA·번호 일괄 · 재고관리 보관위치·출고일 · 마감 뒤 회계 재조정(대상 = 관리·업무관리자) · 퇴사자 정산·내수직원 월정산 · 통장 잔액과 자금 보고 · 카톡 할 일(가짜 거래처 방 「[데모] 한빛모터스 × 수출팀」으로 촬영, PC 연결 단계 포함).
- **jin 결정 반영** — 🚢 운항중 칩은 선적일이 오늘 이전일 때만(배 예약 차 제외, 재고 거래완료/출고완료 분류도 같은 경계) · 취소완료 뱃지 목록·채권관리도 회색 · 퇴사자 정산 숫자에 예치금·이월만 남은 퇴사자 포함.
- **찍다가 고친 것** — 패널 버튼의 자기 저장을 「다른 창이 먼저 저장」으로 오인 · 화면 문구 내부 이름 · EMS/DHL 안내 5:5 규칙으로 · 날짜 아닌 발송 접수일 조용히 빈칸 저장 → 차단 · 발송비 합계 「6만」→ 원 단위 · 퇴사 정산 창 「퇴사정산 :name」 · 카톡 경과 시간 소수(「20.0284시간 전」, Carbon 3) · 카톡 미루기 「날짜 지정」 줄바꿈.
- 잡 5개 success(run 43683200879, headSha `88bfd6e3`) · 3사 `/login` 200. dev 로컬 전체 3,904 통과(건너뜀 1). cherry-pick 27개, docs 커밋 제외. JS 변경 있음 → Ctrl+Shift+R.

## 2026-11-14 (3) — master `157aae71` · 마이그 0 (jin «배포해줘» → «하나만 더 하고 같이», 토요일 저녁)

- **가이드 씬 2묶음 나머지 4장** — 채권관리 · 입금률 게이트에 막혔을 때(운영 60% 회사 기준으로 다시 찍음) · 말소와 말소등록증 전달 · 바이어 정산현황(수수료로 털기 포함). 12장 전부에서 「○○ 로컬 화면에서 ○○ 계정으로 찍었습니다」 출처 줄 삭제(jin).
- **채권담당자 = 따로 지정 안 하면 영업담당자**(표시 규칙, DB 무변경) — 11-14 실측 3사 미수 차 498대 중 지정 0대 · karabaerp 는 영업담당자 ERP 계정 0 → 이름으로 미러.
- 재무 처리 판매 잔금 행 금액이 「원」 고정이던 것 → 차량 통화 · 확정 창 메모칸의 `finance_note` 노출 제거 · 내 [미입금 우회 승인 기록] 뒤 「다른 창이 먼저 저장」 오경고(승인이 updated_at 을 바꿔 자기 패널이 남의 저장으로 봄).
- 잡 5개 success(run 43574939912) · 3사 서버 SHA `157aae71` · `/login` 200. dev 로컬 전체 3,896 통과(건너뜀 1). cherry-pick 8개, docs 커밋(scene-scripts·배포 기록) 제외.

## 2026-11-14 (2) — master `fb4503d4` · 마이그 0 (jin «배포해줘», 토요일 오후)

- **재무 이상이 2차 정산 비용을 넣는다**(jin A안) — ①차량 창 비용 10개(매입가·판매가·환율은 종전 영업·관리 이상) ②2차 대기 정정·노란 띠 = 재무·관리·업무관리자·최고관리자(구 판정엔 업무관리자가 빠져 있었다) ③「명세서 기입」(EMS/DHL 일괄은 관리 이상 그대로) ④선적요청 「2차 비용 (성지 면허비)」 탭·면허비 n/1 — 재무는 그 탭만 보인다. 발견 경위 = 2차 정산 씬을 재무로 찍다 탁송비가 조용히 0원 복원(안내 문구는 「재무가 고친다」). n/1 서비스의 팀 스코프가 재무를 전부 skip 하던 것도 같이.
- 정산 처리 「이 달 2차 일괄 마감 (N)」 = 「2차 가능」 건수(구: 비용 대기 포함) · 정산 창 「비용 합계 (= cost_total, …)」 변수명 제거 · 명세서 창 탁송비 안내의 낡은 「면허비는 선적 묶음 화면」 제거 · 복원 경고 「admin/영업만」 정정.
- 선적요청 「요청 영업」 = 차의 영업담당자 이름(이메일 X) · 차량관리 「묶기」가 바이어 없이 묶던 것(`export_buyer_id ?: buyer_id`) · B/L 문서 안내 「(올리면 거래완료)」.
- **가이드 씬 2묶음 2장** — 「B/L 발급과 거래완료」 · 「2차 정산」(명세서 기입 → 2차 가능 → 일괄 마감, 대상 비용×거래처 표). 가이드 표 스타일.
- **ERP↔board 가이드 링크 없음**(jin «서로 업무 알 필요 없다 — 각자 업무가이드», ERP 계정만 있는 사람은 board 로그인에서 막힘) — 켜는 커밋과 걷는 커밋 둘 다 cherry-pick 해 순수 제거. board 도 같은 날 `69ac70d` 로 제거·배포.
- 잡 5개 success(run 43567567874) · 3사 서버 SHA `fb4503d4` · `/login` 200. dev 로컬 전체 3,892 통과(건너뜀 1). cherry-pick 12개, .md·`scripts/notion-*`(명세서 카드 권한 문구 `456b7801` = Codex 발행 몫) 제외.

## 2026-11-14 — master `bf596389` · 마이그 0 (jin «배포 진행해줘», 토요일)

- **업무 가이드 씬 1묶음 6장 첫 운영 배포** — 차량 등록 · 매입 지급과 딜러 입금완료 알림 · 판매 등록 · 판매 입금 · 수출 탭 · 월정산(제출~최종 확정). 사이드바가 Notion → `/guides` 로 바뀐다. 한 바퀴 순번·폰 폭 줄바꿈(dev `176ee2c9`) 함께. board 세션에 `guides.erp_link_live` 켜도 된다고 통지(켜는 건 board 쪽 jin 승인).
- **판매 잔금 비고 덮임** — 잔금을 만들면 거꾸로 미러된 회수 줄이 잔금을 되쓰며 비고를 「회수: 판매 잔금 자동 미러링」으로 덮었다(3사 10월 이후 1,409줄, 원래 비고는 복구 불가). 막 생긴 미러는 되쓰지 않고, 비고는 채권관리에서 회수 줄 비고를 고쳤을 때만 넘긴다.
- **패널 금액칸 콤마 늦음** — 섬 패널을 열면 금액칸이 새로 생겨 콤마가 다음 왕복(약 3초)까지 안 붙었다(재무 계정 저장 뒤 재열기에서 6칸 6초+ 재현) → `morphed`·`island.morphed` 뒤 포맷.
- 매입 탭 비용 머리글 「비용 9개」 → 칸 수(10). 관제센터: 아침 점검 ✗ 를 이상 감지에 · 「차종 빈 칸」 바이어 미정·바이어 없는 차 제외(dev `05216420`) · GPU PC 야간 조사 텔레그램 시각 표기(03:30 끝나면 바로). karabaerp 아침 점검 「알림톡 발송」은 jin 이 기능설정에서 끔(검사만).
- 카톡 테스트 2파일 시각 고정 — 예시 글 11-10 이 표시 기간 3일 밖으로 밀려 11-14 부터 3건 실패(CI 도 같았을 것).
- 잡 5개 success(run 43535523600) · 3사 서버 SHA `bf596389` · `/login` 200 · `/guides` 302(로그인). master 로컬 전체 3,877 통과(건너뜀 7 = master 의 Notion 테스트·MySQL 전용). cherry-pick 12개, `c66beb23` 의 dev 전용 `scripts/notion-*` 2파일 제외.

## 2026-11-13 (4) — master `d4b991e2` · 마이그 0 (jin «1번으로 해줘, 승인할게», 업무시간)

- **바이어 현금 원장 — 원화 입금이 있는 바이어는 원화 잔금도 원장에서 빠진다.** 종전엔 원화 차량을 통째로 원장 밖에 뒀는데 입금 화면은 원화를 받아, 원화 입금을 넣은 바이어는 입금만 쌓였다(heymanerp 실무 제보 — 원화 입금 2건·원화 잔금 2건·배분 0). 판정 = `BuyerCashService::currencyInLedger()`(외화 항상 / 원화는 그 바이어에 원화 입금이 있을 때만). 원화 입금이 없는 바이어(내수·원화 거래)는 종전 그대로. 채권관리 입금 한도도 같은 판정.
- 잡 5개 success(run 43382691760) · 3사 서버 SHA `d4b991e2` · 3사 `/login` 200. 로컬 전체 3,873건 중 실패 1 = 미커밋 가이드 씬 파일이 만든 사이드바 테스트(이번 커밋과 무관, master 엔 씬 없음).
- **운영 소급 연결(jin 승인, 스크립트 stdin 실행·서버에 파일 없음)** — 「그 잔금을 확정할 때 이미 적혀 있던 원화 입금」에만 연결(오래된 잔금부터 태우면 입금보다 먼저 확정된 잔금이 나중 입금을 먹는다). heymanerp 바이어 #41 잔금 2건 481,005,000 연결 → 남은 원화 현금 5,421,000 / karabaerp #46 2건 15,081,336 · #71 2건 20,800,000 연결 → 둘 다 남은 현금 0. karabaerp 의 입금 전 확정 잔금 7건·#83(원화 잔금 없음)은 그대로.
- ⚠️ 이후 원화 입금을 넣은 바이어의 원화 잔금은 입금을 먼저 넣어야 확정된다(외화와 같은 규칙).

## 2026-11-13 (3) — master `ce08dad6` · 마이그 0 (jin «배포해줘», 16시대 업무시간)
- 카톡 「내 카톡 할 일」 표시 기간 기본 7 → 3일(dev `3151f3e4`, jin «오늘 내가 놓친 게 없나를 보는 용도, 금→월이 3일») · 답글 연결이 놓친 요청 자동 닫기 7규칙(`KakaoAutoClose`, dev `a5498972` — 매입 서식 → 그 차 매입 지급 / 짧은 입금 요청 → 차량번호 답·60분 안 매입 지급 / 파일 요청 → 다른 부서의 파일 / 확인 답 / 이어진 글 / 이어 쓴 글. 저장 없이 보드가 계산, 마이그 0). 근거 = 운영 대화 가상 적용 4회(ssancarerp 수출팀 방 3일, 할 일 73건 중 37건 닫힘 — 맞음 29 · 애매 7 · 틀림 1, 자동 처리 61% → 81%). 버린 규칙은 클래스 머리 주석.
- 업무 가이드 `/guides` 화면 틀(dev `2e1ec13e`) — 씬 0장이라 사이드바는 종전 Notion 링크 그대로, board 링크 꺼 둠. 씬 본문은 주말.
- 관제센터: 끊긴 참조·차종 빈 칸 줄에 차량번호(dev `cb8a887f`) · 「끊긴 컨사이니」는 수출 탭 컨사이니가 살아 있으면 제외(`ab61c59b`) · 「차종 빈 칸」 = 등록 후 15일 넘도록 빈 차만(`09835457`, 실측: 조회 시각을 아는 533대 중 15일 넘겨 조회한 차 3대).
- cherry-pick 충돌 1 = `routes/web.php` 의 dev 전용 `DevUserSwitchController` import(빼고 정리). 로컬 전체 3,870 통과(병렬) + 정리한 master 에서 관련 137건.
- 결과: run 43376605581 잡 5 success · /login 200×3 · ssancarerp·heymanerp SHA `ce08dad6`(karabaerp 는 배포 잡 성공으로만) · heymanerp 표시 기간 3 실측 · 관제 이상 줄 heymanerp 0.
- 미배포로 남은 것(dev): 가이드 화면 순번·폰 폭 수정 `176ee2c9`(board 세션 실측 전달, 씬 올릴 때 같이).

## 2026-11-13 (2) — master `064b008a` · 마이그 0 (jin «배포해줘»)
- 딜러 알림톡 번호 형식 차단(dev `bc1d1bdc`) — 매입 탭 딜러 번호가 휴대폰 형식이 아니면(010 은 11자리) 칸 아래 안내 + 말소등록증·세금계산서·입금완료 발송 차단·경고창(`PhoneFormat::isMobile`, 저장은 안 막음) · 알림톡 로그 검색 하이픈 무시. 계기 = ssancarerp 에서 한 자리 빠진 번호(수기 입력)로 입금완료 2통 미도달. 가드 = `DealerPhoneFormatGuardTest`.
- 정산 엑셀 「비용합계」 앞 비용 10칸 접힘(dev `e2fa78e0`) — `DISPLAY_COST_FIELDS` 만, 없으면 0, 옛 4칸 제외(jin 확정 — 그 값이 남은 차는 10칸 합 < 비용합계).
- 통관 SET 말소증 차종 K8 「승용」 고정 → 승용·승합·화물·특수(dev `7ffd28f1`) — 양식 6개(3사 × Ver.1·2) 흰칸 리터럴 비움(`scripts/fix-clearance-deregistration-vehicle-kind.php`) + 매핑 `'말소증!K8'`. NICE 없는 차는 빈칸. 전체 3,850 통과(병렬).
- 결과: run 43355336076 잡 5 success · /login 200×3 · ssancarerp SHA `064b008a` + 서버 양식 `--verify` 6개 OK(heymanerp·karabaerp 는 배포 잡 성공으로만 확인).
- 남은 것(실무자): ssancarerp 딜러 번호 형식 오류 16대 중 자릿수 오타 4대 정정. 유선번호 12대는 알림톡이 원래 못 간다.

## 2026-11-13 (1) — master `004da9b3` · 마이그 0 (jin «배포해줘»)
- 관제센터 알림톡 숫자 = 「오늘 실패 누적」 → 확인 안 한 실패·미도달(`AlimtalkLog::needsAttention`, 점검줄과 같은 scope, dev `cffe7118`) — 알림톡 로그에서 확인 처리하면 「지금 갱신」에 바로 빠진다. 라벨 「알림톡 오늘 보냄 · 확인 필요」. 응답 키 이름은 그대로. 전체 3,843 통과(병렬).
- 결과: run 43349105494 잡 5 success · /login 200×3 · ssancarerp SHA `004da9b3`.

## 2026-11-12 (13) — master `b2218140` · 마이그 0 (jin «배포해줘» — board 배차 루프 확인 뒤)
- board 탁송 배차 ERP 4건(dev `c1301619`·`074ce8b0`·`0b354b10`): 보관위치 GET/POST(`/api/internal/board/vehicles/{id}/stock-location`, 덮어쓰기·감사·stockLocations() 422·본인 차 403·options) · purchase-sync 보관위치 동봉(빈 칸만, 목록 밖은 그 칸만) · board 요청 note → erp_board_request #{요청내역} 한 줄(금액→계좌→배차) · 감사 라벨 「보관위치 비고」. 스펙 = `docs/integration/board-portal-api.md §16`. board 는 같은 날 먼저 배포(board master 9a1dc25).
- 결과: run 43229558458 잡 5 success · 3사 SHA `b2218140` · /login 200×3 · 새 경로 무서명 401×3.

## 2026-11-12 (12) — master `88db9608` · 마이그 0 (jin «현재까지 먼저 배포해주고»)
- 알림톡 로그 「확인 필요 (N)」 = 목록 필터(머리줄 버튼, 전체 확인은 필터 켠 뒤에만)(dev `759c0567`·`ed15d2c3`) · 모바일 390px 점검 1차 — 기능 불가 5 + 보기 흉함 14(관제 3D pan-y·정산 카드 뱃지/버튼·사내직원관리 버튼 줄·월정산 헤더·승인 링크 금액·바이어 탭/적립금·카톡·수출 탭·루틴 표, dev `ffc3b98e`, 정본 `docs/design/mobile-audit-2026-11-12.md`). 전체 3,837 통과.
- 결과: run 43217939385 잡 5 success · 3사 SHA `88db9608` · /login 200×3. CI 가 npm run build(새 유틸 클래스).

## 2026-11-12 (11) — master `baf14084` · 마이그 1 (jin «배포해줘»)
- `vehicles.imported_at`(엑셀 적재 차 표식) + 관제 「끊긴 컨사이니」에서 적재 차 제외 + `vehicles:mark-imported`(같은 분 20대 이상 = 적재, dry-run/apply)(dev `076c2501`). 배포 전 ssancarerp 바이어 3대 #400→#172 재연결(`buyers:check-dangling --rebind --apply`).
- 결과: run 43204521943 잡 5 success · 3사 SHA `baf14084` · 마이그 Ran×3 · /login 200×3.
- 배포 뒤(jin «진행해줘», 오토모드 그대로 통과): `vehicles:mark-imported --apply` ssancarerp 4,695 · heymanerp 135 · karabaerp 141. 관제 이상 = ssancarerp 「삭제된 컨사이니 222대」 사라짐(남은 것 = 미수 급변 1(11-13 아침 소멸)·빈 칸·카톡) · heymanerp 끊긴 컨사이니 15 → **4대(손입력 차, 진짜 신호)** · karabaerp 0.

## 2026-11-12 (10) — master `01f93efb` · 마이그 0 (jin «배포해줘»)
- 관제센터 SITES — 카드 전부 같은 높이·접힘 통일(GPU PC 메모도 「▸ 메모 · 점검」, 머리줄 = Ollama 응답·확인 시각) + 보드 폭 1400→1720(dev `b46dd091`) · 보드·줄(ERP/BOARD/ETC) 접기 = 칩 한 줄 압축(`● 이름 버전 · 이상 N`, localStorage `ops_sites_fold_v1`, dev `08340db6`). 전체 3,833 통과(병렬) · Playwright 1920px 실측 카드 175px 균일·접힌 보드 66px.
- 결과: run 43193761521 잡 5 success · 3사 SHA `01f93efb` · /login 200×3.

## 2026-11-12 (9) — master `4cd3bb04` · 마이그 0 (jin «배포해줘»)
- 관제센터 사이트 줄 = 왼쪽 머리칸 ERP/BOARD/ETC + 회사 가로 나열(dev `a3df19a9`) · 루틴 칸 = 예약 작업 22개를 한글 묶음 11줄·시각·사이트별 결과로(dev `48228021`, 가드 = routes/console.php 커맨드 전부 GROUPS 에). 로컬 Playwright 로 화면 확인.
- 결과: run 43175735674 잡 5 success · ssancarerp SHA `4cd3bb04` · 허브 ERP 3사 4cd3bb04 ok · /login 200.

## 2026-11-12 (8) — master `7e70a743` · 마이그 0 (jin «배포해줘»)
- 관제센터 3D 지도 안 그려지던 것(x-data 쌍따옴표 ↔ JSON 따옴표 충돌 — Playwright 실측으로 잡음) + 목업 3기둥 배치 복원(dev `a1a2e632`) · 관제 서명 v1 대조·폴백 삭제(dev `c917faed`, board aa0202c·ssancar.com 21217181 도 같은 날 삭제).
- 결과(백그라운드 확인): 배포 잡 3개 success(테스트 게이트 통과) · ssancarerp SHA `7e70a743` · 허브 7칸 전부 ok(ERP 3사 7e70a743 · board aa0202c · ssancar.com 21217181 · GPU 감시 ok) · /login 200.

## 2026-11-12 (7) — master `1ec946c8` · 마이그 0 (jin «좋아. 배포하자»)
- 관제센터 3단계 세컨드 브레인(dev `2cdaf605`) + 관제 서명 v2(nonce 포함, jin 결정)·GPU PC 감시 카드(dev `07e27491`). ssancarerp `OPS_SITES` 재교체(gpu probe, 백업 `.env.bak-20261112-ops3`).
- 같은 날 board master `faebd7a`·ssancar.com `5b0d26cd` 가 v2·v1 둘 다 받게 먼저 반영 → 허브 v2 전환. 며칠 뒤 세 곳 v1 삭제 예정.
- run 43164819703 잡 5 success. 세컨드 브레인 목록은 개발 PC 에서 `ops:brain-sync --push` 로 올림.

## 2026-11-12 (6) — master `417fbb1a` · 마이그 0 (jin «배포해줘» — ssancar.com 추가)
- 관제센터 사이트 줄 ERP / BOARD / ETC(GPU PC·ssancar.com) + 사이트별 path (dev `546a1f2d`). ssancarerp `.env` `OPS_SITES` 7개로 교체(백업 `.env.bak-20261112-ops2`).
- 같은 날 board master `801b381` 두 박스 배포 + OPS_HMAC_SECRET 투입(board 세션) → 허브에서 board 2곳 읽힘 확인. ssancar.com 은 그쪽 `page/api_ops_summary.php` 미배포(jin 승인 대기) → 「미연결」.
- run 43159447597 잡 5 success · ssancarerp SHA `417fbb1a`.

## 2026-11-12 (5) — master `07cdab26` · 마이그 0 (jin «.env 넣고 배포해줘. 금액은 남겨줘»)
- 관제센터 2단계 — 요약 API `GET /api/internal/ops/summary`(VerifyOpsHmac) + `/admin/control`(super + OPS_OWNER_EMAILS) (dev `0d9beb1b`).
- 운영 .env(배포 전, 백업 `.env.bak-20261112-ops`): 3사 `OPS_HMAC_SECRET`(같은 값) · ssancarerp 에만 `OPS_OWNER_EMAILS=wlsdud10074@naver.com` + `OPS_SITES`(6 사이트).
- run 43156048572 잡 5 success · ssancarerp SHA `07cdab26` · config 에 6 sites·owner 읽힘 · /login 200 · 서명 없는 API 401.
- jin 결정: 「미수 하루 급변」 이상 줄의 금액(±N억)은 그대로 둔다.

## 2026-11-12 (4) — master `6cfb09b0` · 마이그 1 (jin «배포해주고, 다음단계 진행해줘»)
- 관제센터 1단계 — 예약 작업 실행 기록 `scheduled_task_runs`(시작·끝·성공/실패·이유, 90일 보관 04:50 model:prune) (dev `df70d412`).
- run 43153095566 잡 5 success · ssancarerp SHA `6cfb09b0` · 마이그 Ran · /login 200.

## 2026-11-12 (3) — master `b6c706fe` · 마이그 0 (jin «신규 버튼 배포해줘»)
- 바이어 목록 「신규 (N)」 버튼 — 배지와 같은 기준(Buyer::scopeNewBuyers), 차량관리 운항중 버튼 모양 (dev `add377b5`).
- run 43149002109 잡 5 success · ssancarerp SHA `b6c706fe` · /login 200.

## 2026-11-12 (2) — master `48fd761b` · 마이그 1 (jin «응 배포해줘»)
- 카톡 읽을 방 이름순 고정 + [전체 체크]·[전체 해제] · 글 0건 방 「아직 읽힌 글 없음」 · 못 읽은 방 「못 읽음」+이유(화면이 에이전트 진행 줄을 넘김, 에이전트 재설치 불필요) · 「내가 맡는 일」 창 다중선택 후 [고른 분야 저장] (dev `d1b78b98`).
- run 43139816972 잡 5 success · ssancarerp SHA `48fd761b` · /login 200.

## 2026-11-12 — master `e1da09ff` · 마이그 1 (jin «배포해줘», 오전)
- 카톡 ② 차량 이어받기 + ERP 카드 · ③ 미등록·ERP 점검·ERP 처리됨 자동 완료(dev `394b2d3e`·`2590df27`). 새 표 `kakao_message_vehicles`.
- deploy run 43133267391 잡 5개 success · 서버 SHA ssancarerp·heymanerp `e1da09ff` 확인.
- 소급 `kakao:link-vehicles` dry-run: ssancarerp 1,432건(차 있는 글 208 · 이어받기 예상 29) / heymanerp 283건(24 · 0). `--apply` 는 jin «소급 돌려줘» 뒤 실행 — ssancarerp self 301줄 · 이어받은 글 29건(전체 336줄 중 차 찾음 304, 글 237건) / heymanerp self 44줄 · 0건.

## 2026-11-11 (3) — master `ef3c4ecd` · 마이그 2 (jin «배포하면서 정리해주라», 18시대)

dev `62afa420`·`1f165f6f`·`098b0580`·`d780f8bf` → master `705ccdc4`~`ef3c4ecd`(cherry-pick 4, 충돌 0).
- 💸 **카톡 비용·한도**: 읽기 범위 3일(`kakao_read_days`, 가장 최근 글 기준 — 에이전트 재배포 없이 ERP 가 자름, 첫 읽기 방당 ≈220→95원) · 한도에 걸려도 **저장은 하고 분류만 미룸**(김다정 10개 방이 0건으로 남아 「나」를 못 잡던 원인) · 한도 안내 = 금액 없는 모달 + 큰 띠 · 카톡 방 아닌 창(저장 창·그림자 창·내보내기 창) 제외.
- 👤 방에서 말 안 한 사람도 다른 방의 카톡 이름으로 「나」 자동(김다정 CIG 컨테이너 실사고 — 운영 room 3 은 jin 승인으로 직접 정정).
- 🏷️ **담당 분야**(마이그 `2026_11_11_000001`): 분류기가 요청마다 분야를 찍고, 본인이 칩으로 고른 분야만 「내 일」(나머지 팀 동료로 접힘) · 「오늘 끝난 것」 = 오늘 답 온 것만.
- 🧾 **board 클레임 미러**(마이그 `2026_11_11_000002`): `POST /api/internal/board/claims`(확정 금액 하나·기각 0원·회차 멱등·바이어 못 정하면 422) + 바이어 「클레임」 탭(적립금과 별도). board 세션에 SHA 통지.
- 확인: 로컬 병렬 3,787 pass · 런 42995058657 잡 5 success · ssancarerp SHA `ef3c4ecd`·마이그 2 Ran · `/login` 200 ×3.
- 운영 쓰기(jin 승인): ssancarerp 바이어 #436 「Argjend DOBRA」(#82 Argjend 로 통합된 중복) — 적립금 2행(#899 +€700 · #1153 취소 −€700, 잔액 0) 삭제 + 바이어 삭제. 같은 돈은 #82 원장에 적립→은행반환으로 정리돼 있음. 지운 행 원본은 감사로그. 차량·정산 등 #436 참조 0 확인.

## 2026-11-11 (2) — master `3596f388` · 마이그 0 (jin «지금 바로 해줘», 15시대 업무시간 — 인보이스 바이어 404 → 승계 안내)

dev `add99b41` → master `3596f388`(cherry-pick 1, 충돌 0).
- 🔁 **`GET /buyers/{id}` — 바이어는 있는데 내 담당이 아니면 404 대신 403 승계 안내**(jin «404 에러 표시보단, ERP 의 관리자에게 바이어 승계가 필요합니다 정도로») — `{message, reason:'handover_needed', buyer_id, current_owner}`. 담당이 다른 영업이거나 비어 있음(그만둔 영업의 바이어 미승계) = ssancarerp 최근 1년 판매 14%·바이어 96명. 연락처 ❌·접근 기록 ❌. board 는 인보이스 드로어에 그 문구를 그대로(board master `bc0ed0c`, 두 박스 선배포).
- 확인: 포털 API 56 pass(전체는 낮 배포 3,775 pass 위에 이 커밋 1개) · 런 42957201506 잡 5 success · heymancar 서버 SHA `3596f388` · `/login` 200 ×3. board 세션에 SHA 통지.

## 2026-11-11 — master `e14a8857` · 마이그 0 (jin «배포해줘», 12시대 업무시간 — 카톡자동화 첫 실사용 제보 3건 + board 클레임 신용도)

dev `f2dca2ea`·`59302bb9`·`c6d627e5`·`2b33e386`·`e2f04e58` → master `d84d9f8f`~`e14a8857`(cherry-pick 5, 충돌 0).
- 🧩 **카톡자동화 — 제보 셋이 전부 분류 품질이 아니었다**(운영 DB 실측, SKILLS §8 #137 · 설계 §12): ①ssancarerp 「확인 필요」 **503건** = 방 하나(267건)를 한 호출로 보내 출력 16k 상한에서 JSON 이 잘림(≈61 토큰/건, 4회 실패·0원 기록) → **60건 조각 분류 + 요청당 40초 예산 → 나머지는 partial, 화면이 `continueClassifying` 로 이어서**(페이지를 열 때도 자동). 실패 호출 토큰도 기록. ②「사진 5장」이 요청으로 = 파서가 본문 없는 머리줄을 직전 메시지에 붙임 → 정규식 수정 + `kakao:resplit-glued`. ③「@이름」만 = 규칙 「호출」로 같은 사람 앞(10분)·뒤(15분) 메시지에 멘션을 붙이고 자신은 빠짐. 반복(같은 사람 10분 안 같은 본문)·구분선도 규칙. ⚠️ 「넵」은 **일부러 모델에**(앞 요청을 닫는 resolves — 실측 확인 137건 중 34건, advisor 가 잡음).
- 🔗 **같은 차량 처리 보고로 서식 요청 닫기**(jin «앞뒤 문맥상 처리됐는지가 중요») — 무사백 방 서식 요청 18건 중 모델이 이은 건 5건. 우리 편이 차량번호·차대번호 끝 6자리를 적어 올리면(「012555 / CALJA 판매 € 6,130」) 다른 사람의 미해결 요청(14일)에 잇는다 → 「오늘 끝난 것 · 자동 완료 후보」.
- 🧮 **board 클레임 보고서 BUYER PRIORITY = `GET /api/internal/board/buyers/{id}/credit`**(jin «그 바이어의 신용도만 가져와») — `{buyer_id, credit_score, credit_grade, credit_available}`, 바이어 id 만(담당 영업 스코프면 ssancarerp 최근 1년 판매 14%·바이어 96명이 404 였다), 연락처 ❌, 감사 `board_buyer_credit_read`. 연락처 통로 `GET /buyers/{id}` 는 종전 그대로(중간에 넣었던 3키는 뺌). board 세션에 SHA 통지.
- 확인: 로컬 병렬 3,775 pass · 런 42954778086 잡 5 success · 서버 SHA `e14a8857`(heymancar·heysellcar 실측) · `/login` 200 ×3.
- 운영 쓰기(jin 승인): `kakao:resplit-glued --apply` — ssancarerp #511(사진 5장 ↔ 서식) · heymanerp #115·#284 → 새 행 3건(type null, 화면이 분류). 🚫 「붙은 행 4+1」이라고 먼저 보고한 건 MySQL `[^]]` 정규식 오파싱 — 실제 3행.
- 🔜 남은 것 = ssancarerp 「내 카톡 할 일」을 한 번 열면 267건 자동 분류(하루 상한 2,000원 안) · 「CIG 컨테이너」 236건은 그 방을 다시 체크해야 · 평가사 방 숫자는 ERP 무관(jin, 결정 불필요) · 인보이스 주소·전화 404(판 영업 ≠ 담당, 바이어 96명)는 별건으로 jin 결정 대기 · 「답한 것 같음」 자동 완료는 보류.

## 2026-11-10 (3) — master `91c743c5` · 마이그 0 (jin «좋아. 그럼 배포해줘», 22시대 — jin 이 heyman·ssancar 두 회사로 실사용 시험하며 잡힌 것)

dev `99a95abc`·`994fabb5`·`c3933cac`·`7b961f3f` → master `38c8966e`~`91c743c5`(cherry-pick 4, 충돌 0).
- 🪤 **설치 .bat 보강** — 떠 있는 에이전트에 먼저 /quit(비밀값 없는 로컬 호출) → exe 는 임시 이름으로 받아 바꿔치기. jin PC 실사고: ssancar .bat 이 에이전트를 끈 직후 같은 파일에 내려받다 실패(«curl (23) write error»)해 설정도 못 쓰고 에이전트도 안 떠 두 회사 다 「끊김」.
- 🏢 **두 번째 회사 연결** — 에이전트가 아직 모르는 회사 페이지의 /ping·/rebind·OPTIONS 도 받는다(전엔 403 → 페이지가 「에이전트 없음」으로 보고 [이 PC 를 내 계정으로 연결] 버튼을 안 띄웠다). 안내 문구(자물쇠/조절 아이콘).
- ⏳ **[이대로 분류 시작] 「분류 중입니다」 창**(wire:loading) — Claude 분류 수 초~수십 초 동안 무반응이던 것.
- 버전은 **1.1.0 유지**(서버 기대값 = exe). 1.1.1 로 빌드된 exe 가 잠깐 jin PC 에 들어가 「옛 버전」으로 막힐 뻔 → 되돌림. exe(15,760,426 bytes) 3사 교체(scp). jin PC 에이전트 = 같은 빌드. jin 실측: 한 PC 에서 heyman·ssancar 동시 사용 OK.
- 확인: 로컬 병렬 3,758 pass · 런 잡 5 success · 3사 SHA `91c743c5` · `/login` 200 ×3 · exe 200 ×3.
- 🔜 다음 묶음 후보: 버전 검사를 「서버 기대값 이상이면 통과」로(jin 11-10 «왔다갔다 안 하게» — 일단 이대로) · 부서별 묶음 보기 · 트레이/자기 업데이트.

## 2026-11-10 (2) — master `3660ee17` · 마이그 0 (jin «응 배포해줘», 21시대 업무시간 밖 — 1차 배포 직후 추가분)

dev `2d373a6f` → master `3660ee17`(cherry-pick 1, README 제외, 충돌 0).
- 🏢 **한 PC 에서 회사 여러 곳**(jin «heyman, ssancar 둘 다 쓰면 둘 다 설치해도 되니?») — 에이전트 1.1.0: 설정을 회사별 `config.<host>.json` 으로, 요청 Origin 으로 회사를 가려 그 토큰으로. 설치 .bat 도 그 파일에 쓰고 옛 `config.json` 은 지움. 기대 버전 `services.kakao_agent.version` 1.1.0.
- 서버: `KakaoAgent.exe` 1.1.0(15,761,387 bytes) 3사 교체(scp). ssancarerp 사용액에 로컬 시험 비용 456.35원(읽기 11회·760건) 회차 1건 삽입(jin 지시).
- 확인: 런 잡 5 success · 3사 SHA `3660ee17` · `/login` 200 ×3 · exe 200 ×3.

## 2026-11-10 — master `1801baba` · 마이그 2 · composer +anthropic-ai/sdk (jin «배포하자. 기능설정은 3사 전부 off 로», 21시대 업무시간 밖)

dev 11-10 코드 커밋 36개(`4770446a`~`e46743f2`) → master `67e1dbc6`~`1801baba`(cherry-pick 36, 문서·`scripts/notion-*`·`docs/` 제외). 충돌 3 = `.gitignore`(dev 판) · `routes/web.php`(dev 전용 DevUserSwitch import 를 빼고 Kakao import 만) · `tests/Feature/NotionGuideAudienceTest.php`(dev 판, master 에선 자동 skip).
- 📱 **카톡자동화 「내 카톡 할 일」 전부** — 테이블 6개(+`local_secret`), Sonnet 5.5 분류(`anthropic-ai/sdk`, 프롬프트 캐시), 수집기 API, Volt 페이지(묶음 9·행 버튼 완료/미루기/이 글 열기), 창 없는 PC 에이전트 `KakaoAgent.exe`(127.0.0.1:47321) + 설정 탭 [이 PC 연결하기](1회용 .bat) + [이 PC 를 내 계정으로 연결], 「나」·「우리 회사」 ERP 명부 자동 매칭 + 부서, 사람이 고친 분류 → 프롬프트 예시, 닫힌 방 자동 열기·메시지 위치 이동(검색칸 포커스일 때만 키), 진행 오버레이, 읽기 상한 완화(오래된 것부터 상한까지), 기능설정 토글 + 공개 범위 「카톡자동화」 칸(헤더 클릭 전체 선택) + 수치 5칸, super 전용 API 사용액 카드. 기획 = `docs/design/kakao-automation.md` §1 #14~#21·§10·§11.
- 서버 준비(배포 전·후): `ANTHROPIC_API_KEY` = ssancarerp·heymanerp `.env`(같은 값), karabaerp 비움(jin) · `KakaoAgent.exe`(15.7MB) 3사 `public/downloads/`(git 밖, scp) · **토글 3사 전부 OFF**(기본값 — jin 이 직접 켬 → 공개 범위 칸 체크 → 실무자 PC 마다 .bat 1회).
- 확인: 로컬 병렬 dev 3,758(포털 문서 3건은 병렬 캐시 충돌 — 순차 통과) · master 체크아웃 병렬 **3,755 pass(skip 7)** · 런 42816198669 잡 5 success · 3사 SHA `1801baba` · 카톡 마이그 2 Ran · vendor anthropic ✓ · `/login` 200 ×3 · `/downloads/KakaoAgent.exe` 200 ×3.
- ⚠️ 운영 첫 사용 때 볼 것: https 페이지 → 127.0.0.1 호출에 브라우저가 「로컬 네트워크 접근」을 한 번 물을 수 있다(허용) · SmartScreen 파란 창(추가 정보 → 실행) · 원격 데스크톱으로 쓰는 PC 는 잠기면 읽기가 멈춘다(에이전트가 안내).

## 2026-11-09 (3) — master `35f718a8` · 마이그 0 (jin «응 배포해줘», 21시대 업무시간 밖)

dev `496e0868`·`2e242a76` → master `ec2525b8`·`35f718a8`(cherry-pick 2, 충돌 0). 둘은 한 쌍 — 첫 커밋이 넣은 패널 띠를 둘째가 걷어낸다.
- 💳 **바이어 목록에 「적립금」 열** — 바이어명·담당자·국가·이메일·전화 다음. 통화별 최신 잔액 한 줄씩(양수 초록·음수 빨강·0 통화 생략·없으면 `-`), 폰 카드에도 💳 한 줄. 잔액은 `SavingsLedger::balancesFor` 로 페이지 바이어 전체를 한 번에(쿼리 2, N+1 ✗) — 적립금 탭·board 포털과 같은 숫자.
- 🧭 **첫 시도는 자리를 잘못 읽었다** — 「바이어 탭 헤더」를 편집 패널 제목줄로 읽어 띠를 넣었고(`496e0868`), jin 이 로컬 8001 에서 보고 «바이어명/담당자/국가/이메일 이런 헤더에» 로 정정 → 목록 표 열로(`2e242a76`). 로컬 확인이 배포 전에 잡았다. 교훈 = 「헤더」가 어느 화면의 무엇인지 한 줄로 되물을 것.
- 가드 `BuyerSavingsHeaderTest`(목록 열 2건 — 행 안 칸만 잘라 검사, 최신 잔액 ≠ 합계, 0 통화 숨김, 음수 빨강, 없으면 `-`). lang `buyer.col_savings`.
- 확인: 로컬 병렬 3,703 pass(스킵 1) · 런 42618767819 잡 5 success(tests/ci · tests/mysql-check · deploy · deploy-ssancar · deploy-karaba) · 3사 SHA `35f718a8` · `/login` 200 ×3. 가이드 소스 변경 없음(새 기능 아님 — 보이는 자리 추가).

## 2026-11-09 (2) — master `8a19319f` · 마이그 0 (jin «테스트 통과하면 배포해줘», 13시대 업무시간 — board 전달분과 묶음)

dev `9ec65c47`·`fd4cb4a7`·`5fe555cb`·`71ba531d` → master `66ebe9b5`~`8a19319f`(cherry-pick 4, 충돌 0).
- 🐛 **드로어 「⏸ 보류 · ➕ 추가 기록」 칸이 프리랜서에겐 안 보였다** — 사내직원 급여 분기(`@elseif(employee…&& canEditPayroll)`) 안에 있었다. 유형 분기 밖으로. jin «뱃지는 잘 나오는데 드로어 클릭하면 상세내용에 안 나온다»(ssancarerp 손세훈·이용빈 보류 2건 처리 불가였음). 가드 `PayoutHoldTest::test_hold_panel_shows_in_the_drawer_for_freelancers_too`.
- 📮 **포털 §13-7 — board 월정산 미러에 보류·추가 내역**(jin 결정: 사유 보냄 · 실송금 계산 없음 · board 는 월별 뱃지만): 배치별 `holds[]`/`extras[]`={month, amount_krw, status, note, released_at}(cancelled 만 제외) · `held_total`·`extra_total` · `adjustments[].kind`·`source_months[]` · `finalized_at` · 보류·추가만 있는 배치도 남김. board 는 dev 구현 완료(`f8e0b65`·`070da7f`), ERP 배포 뒤 jin 허락으로 master. ⚠️ CLAUDE.md 「board 는 heyman 만 연동」은 낡았다 — ssancarboard 도 읽는다.
- 📝 **사내직원관리 「메모」 열** — 이메일 옆, `max-w-[200px] truncate` + title 전체, 폰 카드 `line-clamp-2`(호버 없음 §8 #98). 가드 `SalesmanMemoColumnTest`(렌더 + 빌드 CSS 클래스).
- 🧩 **보류 구성** — jin «이용빈 1,321만 보류인데 추가 300만까지 뜨면 중복으로 보인다 → 최종 금액 하나만, 구성은 그 안에». 단일 출처 `SettlementPayoutBatch::holdCompositionFor`(보류가 지급합계를 넘은 만큼 = 흡수된 추가). 카드 ⏸ 뱃지 툴팁·보조문 「지급 X + 추가 Y」, ➕ 는 흡수 안 된 추가(`extra_outside`)만 · 사내직원관리 뱃지 `extra_shown`·드로어 구성 줄 · 포털 `held_payout_part/held_extra_part/extra_outside_total`. 숫자 무변경.
- 확인: 로컬 병렬 3,701 pass · 런 42554351997 잡 5 success · 3사 SHA `8a19319f` · `/login` 200 ×3. 가이드·스펙 dev `e9d03a6f`·`32bd03ea`.

## 2026-11-09 — master `9a881fae` · 마이그 0 (jin «배포해줘», 11시대 업무시간 — ssancarerp 10월 월정산 마무리가 막혀 있어 즉시)

dev `b1a1adaa` → master `9a881fae`(cherry-pick 1, `config/column_labels.php` 충돌 1건 = dev 전용 「사용자 전환(로컬)」 라벨 → 제외하고 해소).
- ⏸ **지급보류 한도 = 지급합계 + 같은 배치 지급추가(취소 제외)** — jin «지급추가한 금액 포함하여 지급보류 하고싶은데 합산금액이 안 되더라». 단일 출처 `SettlementPayoutBatch::holdBase()`(모델 가드·카드 기본값·힌트·버튼 조건). 실송금 = 지급 − 보류 + 추가라 합산 전액 보류 = 송금 0. 가드 `PayoutHoldTest::test_hold_limit_includes_the_extra_payout_of_the_same_batch`(깨뜨리기 확인).
- 🔒 **승인 더블클릭 잠금** — `approveBy` 트랜잭션 안 `lockForUpdate` + status/step 재확인. 배경 = 11-06 ssancarerp #9 대표 링크가 5초 사이 2번 처리돼 승인행 2·완료 알림톡 2통씩(canDecide 가 트랜잭션 밖).
- 🏷️ 감사 라벨 `payout_approval_reverted`「월정산 대표 승인 되돌림」.
- 🔁 **운영 조치(코드 아님, 배포 전 11-09 오전)** — ssancarerp 월정산 #9(2026-10, 497건 4,953만)를 jin 지시로 **대표 승인 전(상무 서명 직후)으로 되돌림**: 부트스트랩 스크립트 트랜잭션 1회 — 배치 pending·current_step 3·대표 step pending·대표 승인행 13·14 삭제·정산 497건 paid→confirmed(paid_at·2차 대기·박제·동결 비율/건당 NULL, 전부 지급 때 NULL 이었음을 감사 from_null 로 확인)·감사 995줄. 지급추가 300만 줄은 유지((나)). 이유 = 마이너스 조정을 결재 중에 추가하려고. 첫 두 시도는 `users.deleted_at`·`audit_logs.updated_at` 없는 칸으로 롤백(변경 0).
- 확인: 로컬 병렬 3,694 pass · 런 42549237500 잡 5 success · 3사 SHA `9a881fae` · `/login` 200 ×3. 가이드 dev `a5ce5339`.

## 2026-11-06 (2) — master `8d121745` · 마이그 2(`payout_holds.kind` · `settlement_payout_batches.finalized_at/by`, 열 추가만) (jin «다 확인했어. 배포해줘», 15:40대 업무시간)

dev `649be193`·`530f3fa1`·`9d108849`·`827c2021` → master `465ebddc`~`8d121745`. cherry-pick 때 `config/column_labels.php` 충돌 2건 = dev 전용 「사용자 전환(로컬)」 라벨 인접 → 그 줄만 빼고 해소(앞 배포와 같은 자리 — dev `c4a94fee` 가 살아 있는 동안 매번 난다).
- ➕ **지급추가** — 승인된 사내직원 월정산 카드 사람 줄 [➕ 지급추가](금액 +/−, **사유 필수** — 보류도). 대표가 따로 정해 기안자가 기입(결재 안 탐, 권한 = 제출자·최고관리자). 장부 = `payout_holds.kind`(hold/extra). 다음 월정산 줄 `extra_release` 는 송금·회사 부담 지급 둘 다(보류분과 다름). 사내직원관리 「⏸ 보류 · ➕ 추가 기록」 섹션(종류별 잔액·처리 금액·버튼 + 끝난 것·취소까지 기록 표), ➕ 뱃지.
- ✅ **월정산 최종 확정** — 카드 합계 띠 아래 버튼(제출자·최고관리자). 장부 잠금(보류·추가·취소 불가), 도장, **그 달 열린 추가금은 이번 송금에 포함 → 지급 완료**(다음 월정산 중복 방지), 보류 줄 「보류 반영」. 엑셀 확정본 = 제목 「— 최종 확정 날짜 이름」(확정 전 승인 배치는 「(확정 전 — 바뀔 수 있음)」) + 사람별 「실제 송금」 열(지급합계 − 보류 + 추가). 머리에 「실제 송금 ₩」 pill.
- (가) **월정산 밖으로 준 추가금 = 그 승인 월정산 달 회사이익 차감** — 카드 합계 띠(박제 줄 긋고 반영값)·승인 링크·엑셀 요약·관리자 대시보드 companyProfit·월결산 알림톡(지급총액에도 +). 단일 출처 `SettlementPayoutBatch::extraPaidOutsideBySalesman`.
- 버튼 토글: 보류 있으면 [⏸ 보류 취소], 추가 있으면 [➕ 추가 취소](아직 월정산에 안 들어간 줄 전부) — `wire:key` 로 morph 재사용(취소 뒤 옛 확인창) 방지.
- 알림톡 변경 0(문안·변수 그대로, 월결산 숫자만 반영). 확인: master 병렬 3,684 pass · 런 42176352730 잡 5 success · `/login` 200 ×3 · 3사 SHA `8d121745` · 마이그 2 Ran ×3.
- 로컬 실측(배포 전): 관리자 대시보드 회사 순이익 = 같은 날 지급 배치 박제 합과 원 단위 일치(59,632,338). 가이드·카드 dev `db9ba86e`·`57d69a00`·`ede9ab5b`.

## 2026-11-06 — master `6aa3bd69` → `c173c801` · 마이그 1(`payout_holds` 새 표) (jin «지금 방식 이대로 배포해줘», 14시대 업무시간)

dev `9d90f5a6`·`d6a5b8ef`·`b1d971a2`·`ac95bc42`·`8631e557`·`3a2a32a0`·`a71eaad9`(+테스트 수정 `3301b952`) → master `e478a749`~`c173c801`. cherry-pick 때 `config/column_labels.php` 충돌 1건 = dev 전용 「사용자 전환(로컬)」 라벨 → master 에서 제외하고 해소.
- ⏸ **지급보류**(사내직원 월정산이 대표까지 승인된 뒤 사람별 보류 → 사내직원관리 보류금 → 「월정산 추가」(다음 제출 때 「○월 지급보류분」 줄, 회사이익 밖) / 「지급(월정산 밖)」). 금액칸 기본 전액·**일부 가능**(jin «150만 지급·180만 보류»), 처리도 일부 가능(오래된 달부터 줄 쪼개기), 전액 처리는 부호 섞여도 줄 전부. 보류 있으면 송금 총액 줄 긋고 「⚠ 실제 송금액」 크게(합계 띠·카드 아래·승인 링크). 버튼 색은 빌드 CSS 에 있는 slate-600(slate-700 은 없어 흰 글자만 보였다 — §8 #50).
- 📄 **월정산 엑셀 「사람별 지급」·「급여 항목」 = jin 수정본 형식**(`## 2026 수출정산_26.10_ERP_최종.xlsx`) — 제목 2줄·4행 머리·구분 세로 병합·유형색 소계·합계 굵은 선·요약 수식 / 급여 항목은 한 사람 한 줄 표(카드형 폐기, 그 달에 값 있는 항목만, 판매수당 열 없음). 보류 열·실송금 줄은 보류 있는 달만.
- 1차 push(`6aa3bd69`) 런 42165855951 = `tests / ci` **실패 → 배포 3잡 skipped**(게이트). 원인 = `BuyerAccountScreenTest` 가 `assertDontSee('R3')` 인데 Livewire 무작위 컴포넌트 id(`bmAR3a0j…`)에 「R3」 가 섞인 헛실패 — 표식을 `RCPT-NN` 으로 바꿔 2차 push(`c173c801`) 런 42167038158 잡 5 success · `/login` 200 ×3 · 3사 SHA `c173c801` · `payout_holds` 마이그 Ran ×3.
- 로컬 더미 `PayoutHoldDemoSeeder`(미커밋) · 가이드·카드 문구 dev `3317ba26`·`ab776da5`. 🔜 **➕ 지급추가**(jin 11-06 기획 — 보류 장부에 kind=extra, 사유 필수, 지급되는 달 회사이익 차감, 사내직원관리 기록 섹션) 구현 중.

## 2026-11-05 (3)~(6) — master `1ecde6dd` → `7883b5f8` → `2bada98e` → `2feebfae` · 마이그 0 (jin «배포해줘», 17~18시 업무시간)

- (3) `1ecde6dd` 정산관리 — 퇴사 정산 배치로 나간 정산은 목록·담당자 카드에서 제외(이승훈 #6). 런 41993629580 잡 5 success.
- (4) `7883b5f8` 🚨 NICE 원본 섞임 — 차량 편집 열기가 직전 조회 원본(niceRaw)을 안 비워 다음에 저장한 차에 다른 차 NICE 원본이 들어갔다(01부5398 ← 모닝 A011-00048-0140-1414).
  10-02 sync-nice-spec-columns 가 그 원본으로 빈 제원 6칸을 채워 서류에 다른 차 제원관리번호·원동기형식이 찍혔다. openEdit 비움 + 저장 가드(원본 차대번호 ≠ 이 차면 저장 안 함) + `vehicles:clear-mismatched-nice`. 런 41996799515 잡 5 success. (첫 push 는 jin 거절 — 확인 창 직전 안내가 영어였다.)
- (5) `2bada98e` 정리 명령 보완(제원 칸은 제원관리번호까지 그 원본 값일 때만 — 기통수 「4」 우연 일치 보존) + 사내직원 월정산 볼 사람 지정(공개 범위 표 「사내직원 월정산」 칸, 저장 전 = 관리 이상, 라우트 settlement 그룹). 런 42000039159 — `deploy`(heymanerp) 잡이 drone-ssh 다운로드 GitHub 504 로 실패 → `--failed` 재실행 success.
- (6) `2feebfae` 차대번호 비교 영문·숫자만(heymanerp 10러4700 칸 끝 NBSP) + 주석 자리. 런 42003671605 잡 5 success.
- 🧹 **운영 데이터 정리 실행(jin 승인)**: `vehicles:clear-mismatched-nice --apply` — ssancarerp 원본 634 · 제원 칸 283 / heymanerp 128 · 106 / karabaerp 68 · 54. 재실행 0대 확인. 감사 `nice_mismatch_cleared`(ssancarerp 2,330행). 재조회는 실무자(jin «일괄 재조회 하지 말 것»).
  판정 근거 = 원본 차대번호 ≠ 그 차 차대번호 칸, 원본 차대번호가 우리 DB 다른 차 것으로 확인 ssancarerp 633/634 · heymanerp 128/129 · karaba 68/68.

## 2026-11-05 (2) — master `7f6f168f` · 마이그 0 (jin «배포해줘» — 말소 재촉 경매·지급제외 · 알림톡 인원 선택 · 퇴사자 정산 칸, 16:44 업무시간)

dev `430c9935`·`b8ae4997`·`e6885d83`·`8b6dd4e8`·`54cf7517` → master `ad6a5a78`~`7f6f168f`. push = `git push origin master` 단독 → YES/NO.
- 말소 재촉 알림톡: 구입처에 「경매」 차량 = 역할별 날짜 따로(기본 영업·관리 10 · 업무관리자·최고관리자 12, 알림톡 안내) · 담당자 「정산 지급 대상 아님」(ssancarerp 조태신·헤이맨) 차량 제외. 목록·대시보드 「말소 필요」는 그대로.
- 알림톡 안내: 말소 재촉·정산지급 승인완료/반려도 공용 인원 피커(역할 펼쳐 사람 선택, 말소는 역할 줄마다 일반·경매 D+ 칸). 개별 지정 = 그 사람 역할의 날짜.
- 사내직원 월정산: 퇴사 정산 카드 = 맨 아래 「퇴사자 정산 (N건)」 접힌 칸(결재 중이면 펼침). 계기 = 이승훈(#6) 퇴사일을 11-03 최영숙이 지웠던 것(jin 11-05 재입력).
- 확인: master 병렬 3,666 pass · deploy 런 41990065123 잡 5 success · `/login` 200 ×3 · ssancarerp SHA `7f6f168f`.

## 2026-11-05 — master `bd854848` · 마이그 0 (jin «배포해줘» — 현대A1 새 서식 · 바이어미정 토글, 12시대)

dev `69e18789`·`4e3519b5`·`0f8ea6f3`·`4cbb7293`·`f38f8919` → master `d5fff757`~`bd854848`. push = `git push origin master` 단독 → YES/NO.
- 명세서 기입 탁송비 「현대A1」 = 글로비스 9월분 서식(2행~ · F 차량번호 · L 합계 부가세 포함, jin «이게 최종»), 구 서식 폐기. 좌표 파서 차량번호 = 칸 안에서 추출(`35보9567벤츠`). 덮어쓰기 그대로.
  9월 파일 실측(ssancarerp 읽기): 332대 중 이미 같은 값 312(10-05 최영숙 기입) · 바뀔 것 6 · 2차 마감 skip 14 · 미매칭 0.
- 차량관리 「🏷️ 바이어미정 (N)」 토글 — 계약금·매입잔금 요청 줄, 미정 차 있을 때만, 뱃지와 같은 slate(새 클래스 = 배포 빌드).
- 확인: master 병렬 3,662 pass · deploy 런 41960436817 잡 5 success · `/login` 200 ×3 · ssancarerp SHA `bd854848`.

## 2026-11-04 (4) — master `911e251d` · 마이그 0 (jin «배포해줘» — 월정산 엑셀)

dev `274f5dce`·`731a4512` → master `6921a4ba`·`911e251d`. push = `git push origin master` 단독 → YES/NO. 🚫 dev `c4a94fee`(로컬 전용 사용자 전환)는 jin «로컬에서만» — master 제외(라우트 자동 병합, 사용자 전환 흔적 0 확인).
- jin (나) «내수 결재·영업 정산(검차 포함) 전부 엑셀로». 사내직원 월정산 엑셀 = 「사람별 지급」(유형별 묶음·소계·합계, 송금 총액·회사 순이익) + 「급여 항목」(사람별 카드 4장씩) + 종전 요약·담당자별 차량 정산. 내수직원 월정산 엑셀 = 평가수수료 항목 그대로 + 지급합계.
- ERP 월정산·내수직원 월정산 카드 [📄 엑셀] (게이트 = 화면과 같음) · 승인 링크 엑셀도 같은 파일·내수 노출. 숫자 출처 = breakdownForDisplay(), 한국어 고정.
- 배포 전 ssancarerp 읽기 전용 생성 확인: 내수 #8 합계 16,492,770 = 결재 금액 · 10월 사내직원(확정 가정 468건) 합계 108,720,137.
- 확인: master 병렬 3,661 pass · deploy 런 41844688120 잡 5 success · `/login` 200 ×3 · ssancarerp SHA `911e251d`.

## 2026-11-04 (3) — master `d5d23736` · 마이그 0 (jin «배포해줘» — EMS·DHL 마감 차량 금액만 잠금)

dev `47933e3b` → master `d5d23736`. push = `git push origin master` 단독 → YES/NO.
- jin «2차 정산 완료된 건 금액 수정 불가, 텍스트는 수정 가능 — 서류는 3·6개월 뒤에도 보낸다». VehicleShipment 가드 = 금액만(번호·날짜·비고·구분·0원 줄 추가/삭제 통과). 일괄 기입 = 마감 차량 text_only(0원) + 금액은 마감 안 된 차량에 n/1, 전부 마감 + 금액이면 기입 전 차단. 패널 = 마감 차량 금액 칸 읽기 전용·저장도 금액 고정.
- 발송 줄 단위 감사로그(차량에, shipment_added/removed · shipment_* 칸별).
- 알림톡 결재 단계별 기안자 알림 = jin 「제외」(새 템플릿 등록까지는 안 함).
- 확인: 병렬 3,664 pass · deploy 런 41778349171 잡 5 success · `/login` 200 ×3.

## 2026-11-04 (2) — master `7413f20d` · 마이그 0 (jin «배포해줘» — 헤이맨 정산 가져오기 수동 연결·기억)

dev `77242794` → master `7413f20d`. push = `git push origin master` 단독 → YES/NO.
- jin «무사백·조하 클릭도 안 되고 연결 계정도 안 보인다 — 매칭하지 말고 드롭박스에서, 최초 매칭만 하면 유지». 원인(추정·운영 계산) = 공개 범위 「사내직원」 칸 밖 계정 → 후보 0명. 그 계정에도 버튼·금액은 보였다 → 버튼·열기·적용을 사내직원 칸으로 막음.
- 자동 매칭 제거 → 드롭다운 직접 선택(고르면 넣기 자동 체크) → 적용 시 Setting `heyman_payout_links`(헤이맨 id → 이 회사 id) 기억, 다음 달 미리 선택.
- 확인: 병렬 3,662 pass · deploy 런 41775869832 잡 5 success · `/login` 200 ×3.

## 2026-11-04 — master `aea7aafa` · 마이그 0 (jin «같이 배포해줘», 코드 커밋 4개 — 공개 범위·업무관리자·헤이맨 정산 가져오기)

dev `eb716c24`·`27ebec40`·`1b04d8f2`·`4110c36c` → master `bb61822d`…`aea7aafa`. push = `git push origin master` 단독 → YES/NO.
1. **사내직원관리 공개 범위** — 기능설정 표(사람 × 내수·사내직원·검차·관리·수출통관·재무·업무관리자). 체크한 칸의 급여 항목만 사내직원관리에서 보이고 저장(급여대장 업로드도). 후보 = 급여 입력 권한자(재무 포함). 저장 전 = 종전(급여 입력 권한자 모두). 내수 칸 = 내수직원 월정산 지정자. 월정산·결재 화면 무관.
2. **업무관리자 명부** — mirrorTypeFor: manager → staff(「업무관리자」 탭). 구: 미러 안 함 → 관리→업무관리자 전환 시 비활성 → 그 달 급여가 월정산에서 빠짐(ssancarerp 이다은 10월 9줄). 내수직원 월정산 라우트 approve → settlement 그룹.
3. **헤이맨 정산 가져오기**(ssancarerp 사내직원관리) — heymanerp `GET /api/internal/peer/payouts`(VerifyErpPeerHmac, ERP_PEER_HMAC_SECRET, 승인 kind=month 박제의 사람별 payout + 결재 중 목록). **사내직원만**(프리랜서 제외). 승인 전 = 「결재 중(누구 차례)」/「아직 안 올라옴」 경고. 같은 값 안 씀. 헤이맨 정산금 수기 칸도 사내직원만(프리랜서는 예치금만).
- 확인: 병렬 3,661 pass · deploy 런 41771204772 잡 5 success · `/login` 200 ×3.
- **운영 실행(jin 승인)**: `salesmen:sync-staff --apply` — ssancarerp 김담희·이새롬·최영숙 생성 + 문진회·이다은 활성(업무관리자 5명 전부 staff·활성) / heymanerp 이새롬 생성. ⚠️ 최영숙의 옛 행 #17(이름 「임윤태」)은 07-29 소프트 삭제된 것이라 새로 만든 게 맞다.
- **`.env`(jin 승인, 오토모드 해제 후)**: heymanerp·ssancarerp `ERP_PEER_HMAC_SECRET`(같은 무작위 값, 문서에 평문 없음) + ssancarerp `HEYMAN_ERP_URL=https://heysellcar.com` → `config:cache`. 백업 `.env.bak.peer-<시각>`. 실호출 확인: ssancarerp → heymanerp 2026-10 승인 1건(무사백 2,240,619 · 조하 50,000 · 박병훈은 프리랜서라 화면에서 제외) / 2026-11 없음.
- jin 몫: ssancarerp 기능설정 「사내직원관리 공개 범위」 체크 · 사내직원관리 [헤이맨 정산 가져오기] 2026-10 적용 → 10월 사내직원 월정산 제출(지급 11-10). ⚠️ Desktop `ssancarerp.env.txt`·`heymanerp.env.txt` 백업은 새 키가 없다(서버 .env 가 정본).

## 2026-11-03 (심야 3) — master `abb5172c` · 마이그 0 (jin «배포해줘», 코드 커밋 1개 — 로그 기록 누락 보완)

dev `670070a0` → master `abb5172c`. push = `git push origin master` 단독 → YES/NO.
- jin «판매잔금 금액은 로그에 나오는데 환율 기입된 건 안 나온다» — 판매 입금 줄 「생성」·「확정」 요약에 환율이 없었다(수정만 칸별) → `잔금 7,400 USD @1,450 · 날짜`.
- 채권관리 회수 줄 현금·상계·기타·손실(셀러부담) 생성·수정·삭제 = 감사 기록 0 이었다(ssancarerp 10일 현금 4·손실 9) → `PaymentAudit::history*`. 입금(판매 잔금 줄)·적립금(savings_used)·과입금 전환(전환 액션)은 이미 남아 제외.
- 채권관리에서 「입금」 회수 수정 → 연결 판매 잔금 raw update 가 무기록이었다 → `updatingRow`(막 생긴 미러는 제외 — 같은 값 재기록 소음).
- 감사로그 화면: 채권 회수 줄도 차량번호 검색·표시. 점검 결과 이상 없음 = 매입 지급 줄·차량 판매환율(10일 61건)·발송비(84건)·급여.
- 확인: 병렬 3,650 pass · deploy 런 41651049210 잡 5 success · `/login` 200 ×3. 지난 기록은 소급 안 됨(환율 값 자체는 잔금 줄에 있음).

## 2026-11-03 (심야 2) — master `5f10d778` · 마이그 0 (jin «배포해줘», 코드 커밋 7개 cherry-pick — 내수직원 월정산)

dev `57a5b6b3`·`cd3be0ec`·`f88c6463`·`54264661`·`b879d2da`·`1c0b2979`·`69e8466a` → master `83a3ab11`…`5f10d778`. push = `git push origin master` 단독 → YES/NO.
1. **내수직원 월정산**(사이드바 결재/승인, `/erp/domestic-payouts`) — 배치 kind=`domestic`(퇴사 정산과 같은 구조): 그 달 평가수수료 표가 있는 내수직원 전원, 총액 = 급여 줄(총 평가사수수료) 합, 결재선·알림톡은 사내직원 월정산과 같다(제출 칸 「내수 · 이름」, 회사이익 「해당 없음」 — BizM 신규 등록 없음). 달을 닫지 않고 월결산 보고 안 부름. 이월 흡수 안 함(사내직원 월정산 몫). 올린 결재 맨 위·「올릴 달」 칸은 아래·이미 올린 달이면 접힘. 카드 접힌 줄 = 건수 / 회사수익(총 회사수익) / 지급합계.
2. **「월정산 지급」 → 「사내직원 월정산」**. 켜진 회사는 내수직원 카드가 빠지고 「내수직원 합계」 한 줄(건수·회사수익·지급합계 + 그 달 내수 결재 상태).
3. **볼 사람** = 시스템관리자 + 기능설정에서 지정한 관리 이상(`domestic_payout_viewers`). 사내직원관리 내수 탭·평가수수료 업로드·패널도 지정자만. 지정 안 된 결재자는 자기 차례일 때만 메뉴.
4. **회사별 토글** `domestic_payout_enabled_{회사}` — 기본 ssancarerp 켬 · heymanerp·karabaerp 끔(끄면 「내수」 역할까지 숨고 종전 동작).
5. **회사이익 3곳 통일**(월정산 카드·관리자 대시보드·월결산 알림톡, 단일 출처 `BatchPayoutBreakdown::domesticProfitForMonth`) — 켜진 회사는 + 내수직원 「총 회사수익」(평가사 지급 뒤 값이라 지급합계는 다시 안 뺌), 내수 급여는 비용·지급총액에서 제외. 공통 인건비 문구 「급여만 받는 직원」.
- 확인: 병렬 3,647 pass · deploy 런 41630527720 잡 5 success · 3사 SHA `5f10d778` · `/login` 200 ×3 · 운영 토글 실측 ssancarerp(system) true / heyman false / karaba false · viewers 3사 모두 비어 있음.
- 후속(jin): ssancarerp 기능설정 → 내수직원 월정산 → 볼 사람 체크(지금은 시스템관리자만 봄) → 10월 내수직원 월정산 결재 올리기.
- 가이드·카드(dev `beb58793`·`6a824a02`) → Codex 발행.

## 2026-11-03 (심야) — master `2e57390d` · 마이그 0 (jin «응», 코드 커밋 2개 cherry-pick — 정산방식 비율 표시)

dev `ad65ecaf`·`3b30f161` → master `3c1fbcce`·`2e57390d`. push = `git push origin master` 단독 → YES/NO.
- 정산처리 목록 「정산방식」: 자동 프리랜서 건이 「비율 0.0%」(settlement_ratio NULL)로 찍히던 것 → `Settlement::applied_ratio`(정산액과 같은 규칙: 기본 50 / karaba 이익률 구간표). 바이어 비율 건은 「바이어 7:3 · 비율 30.0%」, 사내직원 차등 1억↑ 구간은 「건당 ₩… (차등 · 총마진 25%)」(`per_unit_tier_rate`). 표시만, 정산액 무변경.
- 확인: 병렬 3,633 pass · deploy 런 41597445664 잡 5 success · `/login` 200 ×3

## 2026-11-03 (밤) — master `0d543758` · 마이그 0 (jin «배포해줘», 코드 커밋 3개 cherry-pick — 내수직원 화면 후속)

dev `50610e43`·`ddf416d9`·`a9318a11` → master `f6483882`·`ef6dad7d`·`0d543758`. push = `git push origin master` 단독 → YES/NO.
1. **평가수수료 업로드 크기 안내** — heymanerp 원본 84MB(평가사별 탭 104만 행 서식)가 10MB 에서 막혀 「domesticFile」이 그대로 보였다 → validation attributes 한글 · 업로드 창 「딜러수수료 탭만 새 통합문서로」 안내. (jin 에게 12KB 업로드용 파일 만들어 줌)
2. **내수직원 패널** — 사내직원관리에서 18항목 입력칸 대신 엑셀 머리글 항목·금액만(읽기 전용, 마지막 업로드 달 먼저, 패널 저장이 업로드 값 보존).
3. **화면 다듬기** — 월정산 카드 제목 「평가수수료 (엑셀 항목)」·항목 가독성·총 평가사수수료 강조, 합계 블록 2열, 패널 월 선택 폭. 로컬(ssancarerp 데이터 복사 + 시험 배치 #7) Playwright 캡처로 확인.
- 확인: 병렬 3,630 pass · deploy 런 41588924184 잡 5 success · `/login` 200 ×3

## 2026-11-03 (저녁) — master `51784391` · **마이그 2** (jin «배포해줘», 코드 커밋 2개 cherry-pick — 내수직원 · 캐리비 명세서)

dev `60390f14`·`cebc45f4` → master `8e1d31c0`·`51784391`. push = `git push origin master` 단독 → YES/NO 승인.
1. **내수직원** — 사용자관리 역할 「내수」(로그인 없음) → Salesman type `domestic_staff`(enum 마이그 2026_11_03_000001, 끝에 추가) · PAYROLL_ONLY. 사용자관리 필터 칩에 검차직원·내수직원. 사내직원관리 「평가수수료 업로드」(DomesticFeeImporter: 「딜러수수료_YYYY년MM월」 탭의 「평가사~합계」 표, 엑셀 저장값만·그 탭만 — 실파일 40MB·0.2초) → `domestic_fee_statements`(마이그 000002) + PayrollEntry 「총 평가사수수료」(=송금). 월정산·승인 링크: 검차 → 내수 → 직원 순, 카드에 엑셀 항목, 「내수직원 합계」 줄.
2. **명세서 기입 캐리비** — 대상비용 캐리비 + 거래처 디케이로지스(14행~, F 차량번호·H 금액, 덮어쓰기). 실파일 63대·4,158,000원 · ssancarerp 63/63 매칭(읽기 대조).
- 확인: 병렬 3,629 pass(실패 0) · deploy 런 41581195535 잡 5 success(mysql-check 포함) · `/login` 200 ×3
- 후속(jin): heymanerp 사용자관리에서 평가사 7명 「내수직원」 등록 → 10월 평가수수료 업로드 · ssancarerp 디케이로지스 파일 업로드
- 가이드·카드(dev `d327b19c`·`68baa5e4`) → Codex 발행

## 2026-11-03 (오후 2) — master `499ffc08` · 마이그 0 (jin «배포해줘. 상환된 것도 수정 가능하게», 커밋 1개 cherry-pick — 예치·가수금 날짜 수정)

dev `ba96a279` → master `499ffc08`. push = `git push origin master` 단독 → YES/NO 승인. 구현 = 서브에이전트(worktree) 초안 → main 검토·적용.
- **예치·가수금 목록에서 날짜 바로 수정**(가수금 입금일·경매보증금 예치일, 데스크탑·모바일). 8자리 정규화·잘못된 날짜 거부·바뀐 때만 감사로그. 권한 = canAccessDeposits. 날짜는 정렬에만 쓰여 합계·청산가치·자금 스냅샷 무영향. 상환된 행도 허용(jin 확인). 상환일(repaid_at)은 종전대로 자동.
- 확인: 병렬 3,622 pass(실패 0) · deploy 런 41572005070 잡 5 success · `/login` 200 ×3
- 가이드·카드(dev `5b95bdfd`) → Codex 발행

## 2026-11-03 (오후) — master `24cc787a` · 마이그 0 (jin «처리되어야», 커밋 1개 cherry-pick — 발송비 회사:직원 5:5)

dev `a30d4d4c` → master `24cc787a`. push = `git push origin master` 단독 → YES/NO 승인.
- **발송비(EMS·DHL) 회사:직원 5:5** — `Settlement::shippingFeeEmployeeShare()`(50%). 비율(프리랜서·바이어 비율) = 실지급에서 직원 몫만(구 11-01 전액) / 건당(사내직원) = 건당액 불변, 판정 마진 = 총마진 − 직원 몫 / 회사 몫은 `company_net`(발송비 전액 차감)이 진다. 드로어 미리보기·프리랜서 환산도 직원 몫.
- 적용 범위(jin «아직 지급 안 된 정산부터»): 미지급 + 지급 뒤 2차 대기 비율 정산(지급 뒤 기록된 발송비라 마감 이월에서 직원 몫만 차감 — heymanerp 2건 −14만→−7만 · ssancarerp 20건 −58만→−29만 예상). 사내직원 지급분은 차이 0(실측).
- 확인: 병렬 3,615(뷰 컴파일 경합 3건 → 순차 재실행 23 pass) · deploy 런 41569795694 잡 5 success · `/login` 200 ×3
- 가이드·카드 문구(dev `1d1c9cad`) → Codex 발행

## 2026-11-03 (점심) — master `fcfe1e2e` · 마이그 0 (jin «추천대로 진행», 커밋 2개 cherry-pick — 공개지도 동의 칸 제거 · 도시 추출 보수화) + 운영 데이터 채움

dev `3d906147`·`9fbb711e` → master `6afb7d86`·`fcfe1e2e`. push = Claude 가 정확히 `git push origin master` 로 실행 → ask 규칙 프롬프트로 jin 승인(앞서 막힌 건 `-q` 가 붙어 ask 패턴에 안 걸렸기 때문).
1. **바이어 「공개 지도 이름 노출 동의」 체크칸 제거** — jin 결정: ERP 는 데이터만, 실명 공개는 ssancar.com 관리자 스위치(연동 전 규칙). ssancar 는 map_name_public 을 안 읽는다(그쪽 dev, 배포는 jin 지시). 키는 하위호환으로 계속 나감.
2. **포털 칸 도시 추출 보수화** — 운영 dry-run 오답(이메일·POSTAL CODE :·country:·makkah st·THE·Alb 등 ~30건) 제거.
- 운영 데이터(jin 승인, 빈 칸만·감사 `buyers_portal_backfill`): `buyers:backfill-portal-info --apply` heymanerp 사무실주소 19·도시 12 / ssancarerp 355·93 (재실행 dry-run 0). 본사 엑셀(`본사_바이어_고객관리_유럽_20260623 (2).xlsx`) 대조 ssancarerp 홈페이지 4·전화 6·이메일 2(담당자·국가·주소는 안 바꿈 — ERP 가 최신).
- 확인: 로컬 병렬 3,614 pass · deploy 런 41562749440 잡 5 success · `/login` 200 ×3

## 2026-11-03 — master `b92222f8` · 마이그 0 (jin «1.2.해주고», 코드 커밋 3개 cherry-pick — 명세서 메모리 · 알림톡 09:10 · 홈페이지 https)

dev `3486720b`·`d09fca9f`·`7c073e44` → master `e7e889de`·`23226dd4`·`b92222f8`. ⚠️ push 는 jin 이 `! git push origin master`(자동 모드 판정기가 Claude 의 master push 차단).
1. **명세서 기입 엑셀을 값만 읽기** — ssancarerp 11-02 17:24·23:01·23:29 최영숙(user 3) 128MB 초과 500(차량관리 Livewire, 36~66초). `IOFactory::load()` → `loadCostStatementSheet()`(ReadDataOnly + 빈 칸 버림), 탁송비·면허비·범용 3곳. 합성 파일 758MB/52.7초 → 60MB/14.0초.
2. **알림톡 따라잡기 09:30 → 09:10** — ssancarerp 11-02·03 09:00 BizM SSL 타임아웃 1~2건이 09:30 에 나갔다.
3. **바이어 홈페이지 스킴 보정** — `Buyer::normalizeWebsite()`(저장 mutator + 포털 응답). heymanerp #10 `www.koreancarsks.com` 이 ssancar 지도에서 빠졌었다.
- 확인: 로컬 병렬 3,614 pass(실패 0·skip 1) · deploy 런 41559724819 잡 5 success · `/login` 200 ×3
- 후속: 최영숙 실패 파일 재업로드 확인(jin) · ssancar 크론 뒤 #10 홈페이지 확인(ssancar 세션) · 바이어 「공개 지도 동의」 칸 제거 = dev `3d906147` 다음 배포

## 2026-11-02 (심야) — master `ad7bf01b` · **마이그 1(데이터만)** (jin «배포해줘», 커밋 2개 cherry-pick — 결재 직급 전무 → 상무)

dev `1e42f3c4`(테스트만 — 등급 위 계정 생성 불가 가드) · `ce671c97` → master `935eaf67`·`ad7bf01b`.
1. **결재 직급 「전무」 → 「상무」**(jin «결재트리도, 사용자관리에도 전부»). 직급은 저장값이 화면에 그대로 찍혀 `User::APPROVAL_TITLES` 값 변경 + 마이그 `2026_11_02_000002`(users.approval_title · settlement_payout_batch_steps.title '전무'→'상무', 컬럼 변경 없음). 감사로그 옛 문자열은 그대로.
2. 사용자관리 등급 확인(jin 제보): 관리는 권한 드롭다운 없음·서버 강제, 업무관리자→업무관리자(동급)는 06-30 명세대로 허용. 가드 테스트만 추가.
- 확인: 로컬 병렬 3,612 pass(실패 0·skip 1) · deploy 런 41448907008 잡 5 success · 3사 SHA `ad7bf01b` · `/login` 200 ×3
- 가이드: 카드·재무 가이드 문구(dev `1ceeff70`) → Codex 발행 대기

## 2026-11-02 (밤) — master `23673273` · 마이그 0 (jin «배포해줘», 코드 커밋 1개 cherry-pick — 보험료 명세서 기입 더하기)

dev `e2abc178` → master `23673273`.
1. **보험료 명세서 기입(데일리) = 기존 금액에 더하기**(jin 11-02 «지난번에 덮어쓰기 아니고 + 더해야 한다고 했었는데» — 10-01 구현이 덮어쓰기였다, 지시 기록 누락은 Claude 실수). `BulkVehicleCostService::apply(..., $accumulate)` 보험료만 true, 탁송비·면허비는 종전 덮어쓰기. 미리보기 「현재·이번 파일·결과」 + 더하기 안내. 같은 파일 재업로드는 지문(컬럼+id:금액, Setting `cost_import_fingerprints_{set}`)으로 차단, 알고도 올릴 땐 체크박스.
2. 발단 = ssancarerp 208저2815 조사(읽기 전용): 10-06 패널 수기 7,650 → 11-02 15:21 일괄 307대(이 차 미포함, 전부 기존 0원) → 15:25 패널 수기 7,650→15,300(실무자 더하기). 데이터 피해 0, 정정 없음.
- 확인: 로컬 병렬 3,610 pass(실패 0·skip 1) · 새 테스트 +3 · deploy 런 41404823905 잡 5 success · 3사 SHA `23673273` · `/login` 200 ×3
- 가이드: 챗봇 카드 「명세서 기입」 문구(dev `b8ab81e3`) → Codex 발행 대기

## 2026-11-02 (저녁) — master `aaee8fdf` · **마이그 1** (jin «배포해줘», 코드 커밋 9개 cherry-pick — 자금 보고 「자산 = 자본 + 부채」 + 알림톡 카드 제자리 교체)

dev `427f0aad`·`5fbb0df7`·`7c39c25b`·`3ce3dcbe`·`7e942fb9`·`0f5ba94f`·`64388be9`·`15667ff1`·`bf32ace9` → master `0f9c1ced`…`aaee8fdf`. 체리픽·push 분리, md 혼입 0.
발단 = 조태신 대표 11-02 카톡 «총 미수금 50억 → 36억 … 그 밑에 총 운영 자금이 있어야 자금 관계가 명확 … 자산 = 자본 + 부채 … 외부 투입이 없으면 총자산은 형태만 바뀌어야».
1. **자금 보고 링크 페이지**(`a/capital/{날짜}`) 맨 위 카드 「자산 = 자본 + 부채」 — 총자산(현금+미판매재고+미수+보증금) / 부채(미지급+가수금) / 자본(=굴리는 총 자금=순자산) 세 묶음 **기본 접힘**, 펼치면 구성. 빌린 돈(가수금)·경매장에 맡긴 돈은 한 번 더 접힌 목록(행별). 각 줄 오른쪽 작은 숫자 = **7일 이상 앞선 스냅샷 대비 변동**(`CapitalStatusService::compare()`), 아래 한 줄 「총자산 변동 = 부채 변동 + 내 돈 변동」. 공식 변경 0 — `derive()` 에 `total_assets_krw`·`liabilities_krw` 추가.
2. **미수 두 기준**: `cash_snapshots.receivable_frozen_krw`(마이그 `2026_11_02_000001`, null 허용) = 채권현황 알림톡과 같은 판매환율 캐시 합. 페이지는 「받을 돈(굳힌) + 환율 재평가(오늘 $·€ 표시)」. 구 스냅샷은 null → 환차 줄 없음.
3. **알림톡 자금보고 카드 제자리 교체**(`erp_capital_weekly`, jin «v2 따로 두지 말고») — 강조 `#{총자산}`('총자산 80.0억') / `자본+부채·#{기준일}` / 아이템 자본·부채 두 줄('36.4억 (+5.02억)') / 본문 새 문장. 🚨 **3사 BizM 수정 승인 접수 완료(jin 11-02)** — 승인이 11-09(월) 09:00 전에 안 난 회사는 그 회사만 발송 실패 로그 → 금요일 승인 확인, 미승인이면 토글 OFF. 등록본 = `scripts/alimtalk-capital-weekly-xlsx.php --apply`(`upload_erp_{회사}_자금보고_총자산_재등록.xlsx`).
4. **환율 오타 필터** `FX_SANE`(USD 800~2,500 · EUR 900~3,000) — heymanerp 실측 최근 EUR 판매차 환율 **12**(`#413`)·**11,111**(`#408`)·**1**(`#331`)로 10-29 미수 126억·10-30 순자산 −3.45억이 박혀 **11-02 09:01 대표에게 발송**됐던 결함. 정정은 실무자(jin 전달) → 「지금 값으로 다시 계산」.
5. **테스트 발송 버튼** — 자금보고 테스트 발송이 「자금 보고 보기」 서명 버튼 없이 나가 K108(로컬 실측) → `reportButtons()` 를 cron·sendTest 공유. 로컬에서 ssancarerp 계정으로 jin 번호 1통 sent(괄호 `+` 부호 BizM 통과 확인).
- 확인: 로컬 병렬 3,607 pass(실패 0·skip 1, `bf32ace9` 뷰 변경은 페이지 테스트 10건) · 새 테스트 +8 · deploy 런 41386842384 잡 5 success · 3사 SHA `aaee8fdf` · `/login` 200 ×3
- jin 몫: 금요일 3사 승인 확인(미승인 → 토글 OFF) · heymanerp 환율 3대 정정 뒤 「지금 값으로 다시 계산」 · (승인 뒤) 기능설정 테스트 발송으로 대표에게 바른 수치 1통 · 알림톡 v2·v3 코드 정리(별건)

## 2026-11-02 — master `6a4e4884` · 마이그 0 (jin «배포해줘. 기본은 전부 off로», 코드 커밋 5개 cherry-pick — 체리픽·push 분리, §8 #132 적용)

dev `729daeda`·`46605c37`·`14247b53`·`682b7ec1`·`1c1ad960` → master `e8f3018a`…`6a4e4884`.
1. **B2B 파트너스 회사별 토글** — 기능설정(시스템관리자) 「B2B 파트너스 사용」, `Setting::b2bPartnersEnabled()` = `b2b_partners_enabled_{회사}`, **기본 꺼짐** → 배포 즉시 3사 전부 숨음(메뉴·뱃지·토글 버튼·필터·판매탭 거래 유형·바이어 목록 B2B 열·패널 블록·계약서 업로드). 저장된 값은 보존. 감사 `b2b_partners_toggle_changed`. 포털 2단계 칸은 토글 밖.
2. **바이어 포털 칸 일괄 채움 명령** `buyers:backfill-portal-info`(dry-run 기본 · `--apply` · `--whatsapp`) — 주소→사무실 주소 복사, 도시는 보수적 추출(국가 토막·우편번호·번지 표식 제거, 거리/숫자면 모름). 운영 미리보기(읽기 전용 프로브) = heymanerp 주소 19 → 도시 13 · ssancarerp 355 → 116. **실행은 jin 결정 뒤.**
- 확인: 로컬 병렬 3,601 pass(실패 0·skip 1) · deploy 런 41372850296 잡 5 success · 3사 SHA `6a4e4884` · `/login` 200 ×3
- jin 몫: 기능설정에서 쓸 회사만 B2B 켜기 · 강지나 부장 안내 · 실무자 포털 정보 기입 · 일괄 채움 적용 여부(미리보기 https://claude.ai/artifact/TRELKQ7MtAPUS8Jx2NxsKJ)

## 2026-11-01 (저녁) — master `cb3d8ba4` · **마이그 1** (jin «배포해줘», 코드 커밋 8개 cherry-pick — B2B 파트너스 1차 + ssancar 포털 2단계)

dev `4e4d2496`·`6b5ed17c`·`289309a8`·`9da40b92`·`b6dfe1e6`·`a3d59ad0`·`d4737015`·`32ab5285` → master `33ef0be0`…`cb3d8ba4`. ⚠️ 7번째 커밋에 dev 전용 `docs/design/b2b-partners-2026-10-30.md` 가 섞여 modify/delete 로 멈췄는데 `&&` 사슬의 파이프가 exit 를 지워 **6/8 상태(`1d3664f0`)로 1차 push·배포**가 먼저 나갔다(full10 통과본이라 동작 정상) → 충돌 해소(삭제 유지) 후 2개 이어 올려 `cb3d8ba4` 로 닫음. SKILLS §8 #132.
1. **B2B 파트너스 1차**(강지나 부장 요청서 10-29, jin 11-01 확정 — `docs/design/b2b-partners-2026-10-30.md`): 바이어 패널 「특수계약 관리대상」(관리 이상, 감사) · 계약서 N건 업로드/교체(보관 `superseded_at`)/열람(감사) · 사이드바 「B2B 파트너스」 = 바이어 관리 `?b2b=1` · 목록 B2B 뱃지 + DP/FD 개수(차량에서 센다). 차량 판매 탭 「거래 유형」 DP/FD(관리 이상, 영업은 읽기 — 키를 안 실어 값 보존) · 바이어 변경 시 자동 해제(감사 `deal_type_cleared_on_buyer_change`) · 뱃지 = 차량관리 **바이어 옆**(바이어 컬럼 꺼지면 차량번호 옆) · 채권관리 차종 옆 · 운항 토글식 DP/FD 버튼(대수, 채권은 미수 합계) · 내보내기 `deal` 미러. 「뱃지 없음」 버튼 없음(기존 바이어 = 기본)
2. **ssancar 포털 2단계**: `/buyers` 행에 website·office_address·city·whatsapp_phone·photo_url·photo_updated_at·map_name_public·api_linked. 바이어 패널 「포털·지도 정보」(실무자 기입, 공개지도 동의·API 연동은 관리 이상). **photo_url = ERP 도메인 서명 링크**(60분, `signed`, HMAC 그룹 밖, 바이트 MIME 판정) — ssancar fetcher 가 ERP 호스트만 받음. 🚫 관리대상·DP/FD·계약서는 포털 비노출(테스트)
3. 마이그 `2026_11_01_000001`: buyers 9칸(bool default/nullable) · vehicles.deal_type string(2) index · buyer_documents 신규 — 3사 안전
- 확인: 로컬 병렬 3,596 pass(실패 0) · 새 테스트 13(B2B 11 + 포털 2) · ssancar 로컬 e2e 2회 통과 · deploy 런 41295598613 잡 5 success · 3사 SHA `cb3d8ba4` · `/login` 200 ×3
- jin 몫: 강지나 부장께 완료 안내(요청서 07 기준 6개 충족) · 실무자에게 바이어 포털 정보(사진·홈페이지·WhatsApp) 기입 안내 · 채권관리 뱃지 위치(차종 옆 유지 여부) · B2B 2차(보험 가입 특수계약 별도 관리) 범위는 추후

## 2026-11-01 (점심) — master `ece49295` · 마이그 0 (jin «배포해주고», 코드 커밋 2개 cherry-pick)

dev `5cfb0172`·`45620a9d` → master `d1c2eb60`·`ece49295`.
1. **정산처리 드로어 건당 미리보기 = 모델**(heymanerp 59오5691 조하: 목록 5만 ↔ 드로어 10만) — 수출·karaba 건당 분기가 「칸이 비면 10만」을 자기 코드로 그렸다 → `perUnitPreview()` 로 승계 5만·tier(1억↑ 25%·100만↑ 20만)·tier OFF 를 모델과 같게. 목록 「건당」 열도 자동 건 ₩0 → 실제 적용액
2. **발송비(EMS·DHL) 규칙 변경(jin 11-01)** — 비율(프리랜서·바이어 비율 사내직원)만 실지급에서 전액 차감 / 건당(사내직원)은 건당 그대로, **판정 마진 = 총마진 − 발송비**(음수 → 건당 0·발송비 회사 부담, 양수 → 그 금액으로 차등). `total_margin`·`company_net` 공식 불변. 단일 출처 `Settlement::shippingFeeDeducted()`·`autoPerUnitAmountAt()`. 구(08-31) 두 유형 전액 차감은 손해차량에 마이너스 지급. 적용 = 미지급부터(11-10 1차 정산), 지급 건은 박제. 실측 heymanerp 미지급 사내직원 17건: 건당 변동 0 · 실지급 +361,335 · 마이너스 4건 → 0 (ssancarerp 는 분류기 차단으로 미실측 — 배포 뒤 jin 확인)
- 확인: 로컬 병렬 3,583 pass(실패 0·skip 1) · deploy 런 41271277494 잡 5 success · 3사 SHA `ece49295` · `/login` 200 ×3
- 기록: CLAUDE.md 정산 공식 박스 · SKILLS §8 #131 · 가이드/카드 문구(dev `2792c449`)

## 2026-10-30 (저녁) — master `a2442c83` · 마이그 0 (jin «배포해줘», 코드 커밋 1개 cherry-pick)

dev `a9aa572d` → master `a2442c83`. ssancar.com 은 이 SHA 를 받은 뒤 자기 쪽(009 SQL → 코드)을 올린다.
1. **ssancar 바이어 지도 1단계** — `GET /api/internal/portal/buyers` 각 행에 `contact_phone`(원문) · `whatsapp_phone`(1단계 늘 null) · `consignees[]`(활성만·삭제 제외·9칸: id·name·contact_name·contact_phone·contact_email·address·country_code·is_bl·last_used_at). jin 이 08-28 「연락처 비노출」 정책을 열었다(ssancar 는 관리자·담당 영업 화면만, 공개 지도 ✗). `is_bl` = `vehicles.bl_consignee_id` 사용 이력(삭제 차 제외), `last_used_at` = bl_issue_date 최댓값(없으면 updated_at) `Y-m-d`. 🚫 컨사이니 memo·id_value·tax_number·eori_number 는 계속 닫힘. 정본 = ERP_연동_통합정리 v1.20 · 기록 = `docs/integration/ssancar-portal-collab.md` 2026-10-30
- 확인: 로컬 병렬 3,580 pass(실패 0·skip 1) · ssancar 로컬 e2e(8001) 21 buyers/13 consignees 통과 · deploy 런 41018985685 잡 5 success · 3사 SHA `a2442c83` · `/login` 200 ×3
- 2단계(사진·홈페이지·WhatsApp 칸 신설)는 B2B 파트너스와 묶어 주말 착수
- ssancar.com 운영 배포 완료(같은 날 저녁, prod-mirror `038048f` · RDS 009 · 코드 6파일). 운영 첫 pull(봉투 게이트 통과): heymanerp 34 · ssancarerp 430 바이어 → contact_phone 369행 · whatsapp_phone 0 · consignees 446행 → ssancar 저장 profiles 464 · consignees 627 · 전화 있는 바이어 366. 공개 API 에 연락처 키 없음 확인(ssancar 세션). 이후 6시간 크론

## 2026-10-30 (오후) — master `f25492a4` · 마이그 0 (jin «배포해줘», 코드 커밋 3개 cherry-pick)

dev `ae7e80ba`·`96e4b2fc`·`4f3a7611` → master `e328a4b8`·`67e7cda6`·`f25492a4`. 양식 xlsx 3개 포함(양도증명서 3사 재생성).
1. 차량관리 **선적일·ETA·VSL·반입지 일괄 = 체크한 차량만**(선택 배너 버튼 `openBulkDate('selected')`, 상단 버튼은 종전대로 필터 전체). 단일 출처 `bulkDateTargetQuery()` — 선박명·반입지 충돌 경고·컨테이너 접두어·apply 전부. 모달 「N대」= `bulkDateTargetCount`(스코프 밖 제외, §8 #67 — 종전엔 필터 페이지네이터 total). 성공해도 선택 유지
2. 알림톡 **매입대금 입금완료(구·v2·v3)도 대체문자(LMS)** — heymanerp 딜러 K101(카카오톡 미사용·7일 미접속) 실사례. 문자엔 버튼이 없어 본문 끝에 「이체확인증 보기: URL」 줄(`smsButtonLines`). 발신번호 비어 있는 회사는 안 얹음(ssancarerp·karabaerp 는 기능설정 「대체문자 발신번호」 확인 필요)
3. **양도증명서** — 잔금(AE16)은 매입가 − 확정 계약금에서 자름(heymanerp 46가8211: 매도비 590,800 을 잔금 행으로 지급해 16,030,800 으로 찍히던 것 → 15,440,000·10-12), 서명줄 양도인 G45 🟡 갑 성명 · 양수인 AC45 회사명(빌더가 양식에 박음). 단일 출처 `TransferCertificateMapping::balancePaid()`
- 확인: 로컬 병렬 3,577 pass(실패 0·skip 1) · deploy 런 41007799435 잡 5 success · 3사 SHA `f25492a4` · `/login` 200 ×3
- 가이드·카드 소스 같은 날 dev 반영(`d549285a`·`698c29ed`·`9088c41b`) — Notion 발행은 Codex `--verify`

## 2026-10-29 (저녁) — master `16a308c9` · 마이그 0 (jin «지금 배포해줘», 코드 커밋 1개 cherry-pick)

dev `d29c905f` → master `16a308c9`. board 는 먼저 배포됨(master `8035131` — 재전송에 `amounts_overwrite: true` 동봉·구매확정 USD 환율 필수·선적요청 `freight_skipped` 표시).
1. purchase-sync 재전송 **금액 덮어쓰기** `amounts_overwrite`(jin, board 세션에서 결정 → 이 세션에서 확인) — 판매측 6칸만(판매가·통화·환율·운임비·USD 운임비·USD 환율), 안 보낸 칸 안 지움, 같은 값 제외, 응답 `fields_overwritten[]`, 감사 출처 행 `purchase_sync_amounts_overwritten`. 🔒 2차 마감 = `ledger_closed` · 정산 confirmed/paid = `settlement_locked` → 6칸 건너뜀(`fields_skipped.amounts`). 판매가만 오면 기존 환율 유지
- 확인: 로컬 병렬 3,568 pass(실패 0·skip 1) · deploy 런 40821903955 잡 5 success · 3사 SHA `16a308c9` · `/login` 200 ×3
## 2026-10-29 (오후) — master `8347b1e5` · **마이그 1** (jin «좋아 이제 배포해줘», 코드 커밋 9개 cherry-pick — 주말 개발 4갈래 + 당일 추가 3건)

dev `4c88f02b`·`7412e92d`·`ec19b348`·`664cf7ca`·`2127f222`·`ffed97aa`·`6fddf0ee`·`757aafc9`·`a8e5e3fa` → master `88676557`…`8347b1e5`. `docs/integration/*.md` 는 modify/delete → 삭제 유지. board 는 먼저 배포됨(master `be8de72`, 13시경) — ERP 가 오르면 재배포 없이 활성.
1. ④ purchase-sync 딜러 서류 OCR 동봉(`seller_company/ceo/phone` → 구입처 「법인명/대표자」·국내 딜러 알림톡 번호 하이픈, 빈 칸만, `deregistration_notice_phone` AUDITED)
2. ③ 포털 적립금 — `/by-buyer savings_balances[]` + `GET /buyers/{id}/savings`(note 없음, 본인만 404). `SavingsLedger::balances()` 단일 출처(바이어탭 2곳도)
3. ② 송금인 Name·ID — `vehicles.remitter_name`·`remitter_id`(encrypted) 마이그, 기본정보 탭 영업담당자 아랫줄 2칸(차량번호 칸 너비), 검색 이름만, `POST /vehicles/{id}/remitter` 덮어쓰기(본인 차 403), 동봉 빈 칸만, `GET /buyers/{id}` 주소·전화 + 감사 `board_buyer_contact_read`
4. ① 컨테이너 운임비 USD 1/N × (USD 환율 ÷ 판매 환율) → `transport_fee` 빈 칸만, `freight_skipped {id: no_rate|ledger_closed}`
5. 묶음 미수 판매 통화별(`unpaid_by_currency`·차량 행 `unpaid`), ERP 선적요청 카드 통화별 표시(원화 툴팁)
6. 재고 (가) — 선적일 ≤ 오늘이면 출고일 없이도 재고 제외·출고완료 탭(`scopeLeftStock`/`scopeStillInYard`, board `/inventory shipped_out` 동일). 배포 즉시 3사 902대 이동(ssancarerp 857 · heymanerp 38 · karabaerp 7), 데이터 무변경
- 확인: 로컬 병렬 3,564 pass(실패 0·skip 1) · deploy 런 40816008297 잡 5 success · 3사 SHA `8347b1e5` · `/login` 200 ×3
- 후속: board 에 SHA 통지 · 실무자 안내(재고 902대 → 출고완료 탭, 출고일 빈칸) · 운영 첫 사례 = 컨테이너 묶음 sync 때 `transport_fee` 환산·정산 블로커 해제 확인
## 2026-10-29 (오전) — master `d1dc4cc0` · 마이그 0 (jin «이거 지금 배포해줘» → 즉시, 코드 커밋 1개 cherry-pick)

dev `80ef6c73` → master `d1dc4cc0`.
1. 차량 편집 패널 헤더 — 「차량 수정」 아래 **차량번호 · 차대번호**(NICE 등록 칸 `nice_reg_vin`, 대문자) 한 줄, 없으면 「차대번호 없음」. 연한 회색 작은 글자 → 굵고 진한 글자(gray-900 / 신규 직후 emerald-800). 보증금·바이어 미정 배지는 그대로 뒤에. lang `vehicle.panel.vin_none`, 가드 `VehiclePanelHeaderVinTest`
- 확인: 로컬 병렬 3,539 pass(실패 0·skip 1) · deploy 런 40798726509 잡 5 success · 3사 SHA `d1dc4cc0` · `/login` 200 ×3
- 가이드·카드: 헤더 설명 없음 → 수정 없음
## 2026-10-28 (오후) — master `2349598f` · 마이그 0 (jin «지금 1,2 배포할 수 있나?» → 즉시, 코드 커밋 2개 cherry-pick)

dev `4cfbc6aa`(scripts/notion-* 2개는 modify/delete → 삭제 유지)·`76f6d618` → master `82151b99`·`2349598f`.
1. 입금완료 📨(계약금·잔금) — 딜러 번호가 비어 있으면 **담당영업(사내 수신자)에게만**(v2/v3 본문 「딜러와 사내 담당 임직원」). 사내도 아무도 못 받으면 오류 토스트. v1(옛 템플릿)은 종전대로 번호 없이는 차단. 번호칸 힌트·가이드·카드 한 줄
2. board `GET /buyers`·`/consignees` **`scope=all`** — `salesman_email` 이 이 회사 ERP super 계정(`users.permission='super'`) 이메일일 때만 전 활성 바이어·컨사이니(판정 ERP, 그 외 403). 행에 `salesman_id`·`salesman_name` 추가. e2e 시험용(jin). board 는 super 로그인 때 플래그 한 줄(배포 요청함)
- 확인: 로컬 병렬 3,537 pass(실패 0·skip 1) · deploy 런 40645833957 잡 5 success · 3사 SHA `2349598f` · `/login` 200 ×3
- ✅ board 도 같은 날 배포 master `f525c3b`(heymanboard·ssancarboard success, 마이그 0) — super 로그인 시 `scope=all` + 드롭다운 「· salesman_name」. 담당 자동 배정 안 함(jin: super 확정은 시험용·즉시 삭제). 후속: jin board super 매핑에 ERP super 이메일 → e2e 시험
## 2026-10-27 (저녁) — master `123ffd55` · **마이그 1** (jin «배포해줘», 코드 커밋 4개 cherry-pick)

dev `7bd8bec4`(.md 빼고)·`da5efc84`·`cd3ce485`·`2eae1b67` → master `61ccdfd6`·`fb4c6c11`·`58b564e1`·`123ffd55`. `board-portal-api.md` 는 modify/delete 충돌 → 삭제 유지. dev 전용(개발 현황판 동기화 `b88b18d2`·가이드 2건) 제외.
1. board 입금요청 「재전송」(jin 승인, board 세션 §11 합의안 M1~M4) — `board_requests.resent_count`·`last_resent_at`, POST `resend` 분기(금액 같음 회차+1 / 다름 갱신+회차 / ≥5 `resend_limit` / open 없음 신규 / 판매대금확인 무시), 응답 `resent[]`, GET `resent_count`·`last_resent_at`·`resend_limit`, 알림톡 「(재전송 N회)」, 벨 재알림, 감사 `board_request_resent`, 드로어 배지
2. 차량관리 선적일·ETA·VSL 일괄 모달에 「반입지」 — 수출 탭과 같은 항구 목록, 수출 진입 게이트(말소·컨사이니·입금률) 걸린 차는 `gate:사유` 로 제외, 섞인 반입지 경고
3. 도착후미수요약 본문 → 「[사내 업무용] … 채권 담당 임직원에게 매주 보내는 사내 알림입니다.」(2차 반려 대응, jin 안 3) — 승인 전이라 발송 0, 코드=등록본
- 확인: 로컬 병렬 3,531 pass(실패 0·skip 1) · deploy 런 40499856625 잡 5 success · 3사 SHA `123ffd55` · `/login` 200 ×3 · ssancarerp Pending 0 · 가이드 `--verify` 새 불일치 0(카드·가이드 한 줄씩 추가)
- 후속: board 세션 배포(ERP 선배포 통지 완료) → jin 실호출 1건 대조 · 도착후미수요약 3차 재신청(jin) · 선적 임박 선박 묶음 첫 발송 로그(10-28)
## 2026-10-27 (점심) — master `ec5591e2` · 마이그 0 (jin «배포할거 배포해줘. 점심시간이다», 코드 커밋 3개 cherry-pick)

dev `31fff15b`·`c57051fe`·`e956bd5a` → master `8ed65c69`·`61c5a696`·`ec5591e2`. dev `87a6a127`(SKILLS.md + dev 전용 `scripts/alimtalk-build-upload.php`)은 제외.
1. 알림톡 실패 → 대체문자 성공(M000)은 「도달」 — 주의 배지·야간 점검(`alimtalk_failed`)·사이드바에서 제외. 로그 사유 칸에 「알림톡 실패 K101 → 문자로 도달」 회색. `alimtalk:poll-report` 가 옛 미도달 행을 저장된 응답으로 재분류(API 0회) — ssancarerp 1건은 다음 폴링에 자동 해소
2. 목록형 알림톡 6종 폰 폭 형식(jin 10-27, 아티팩트 「알림톡 모바일 미리보기」) — 보증금 독촉·말소 필요·도착 임박(🚢 선박 › ★ 바이어 › 차량)·도착 후 요약(★ 바이어 · ETA / n대 · 만 · N일 지남)·판매 미입금(합계 줄 + ★ 바이어 › 차량)·선적 임박(⚠ 우회 블록 + 🚢 선박·선적일 › ★ 바이어). 전부 `#{…목록}` 변수 안쪽 — BizM 재검수 0
- 확인: 로컬 병렬 3,519 pass(실패 0·skip 1) · deploy 런 40442477804 잡 5 success · 3사 SHA `ec5591e2`(읽기 프로브) · `/login` 200 ×3 · 가이드 `--verify` 새 불일치 0(옛 카드 4장은 결정 대기 그대로)
- 후속: 새 형식은 10-28 평일 09:00 발송분부터. 선적 임박의 선박 묶음은 운영 실측 전(8010 사본 없음) — 첫 발송 로그에서 「선박 미입력」 묶음 비율 확인
## 2026-10-26(3차, 저녁) — master `c8f12fc5` · 마이그 0 (jin «배포해줘», 코드 커밋 8개 cherry-pick)

dev `73c2ede7`·`2cb12f2b`·`da155728`·`d3aa3139`·`dbfeff1b`·`284de182`·`97e310fd`·`1406e20d` → master `a4d2aa6a`…`c8f12fc5`. dev 전용 `scripts/notion-cards/cards.json`·`notion-guide-publish.php` 는 충돌 → 삭제 유지.
1. 채권관리 🚢 운항중 / ⚓ 도착예정 토글(버튼 숫자 = 미수 대수·합계, 바이어·담당자 AND, KPI 따라감)
2. 「도착 임박 잔금 안내」 보강 — 리드 = 기능설정 ETA 임박 일수(기본 10), 배별 묶음, [100% 미수][우회 승인][선적대기 허용 항로], 바이어 합계(재승인 없음, 즉시 적용)
3. 「도착 후 미수 요약」 신규(`erp_arrived_unpaid_weekly`, 월 09:00, 바이어별 묶음) — 3사 스케줄 등록 확인. **BizM 승인 뒤 tmplId 입력 전까지 skipped**
4. 통장 마감잔액 기준일 ‹ › 화살표(하루씩, 오늘 뒤 비활성)
5. 과입금 잡손실·회사이익 전환 collector_id 버그(Salesman id → users.id, §8 #126) — ssancarerp 관리 일반사용자 전환 복구
6. 사용자관리: 권한 하위 묶음 칩(역할/직급) + 두 열 카드 + UX 재편(위임 한 줄·등급순 정렬·캡션·아바타)
7. 담당 영업 위임: 관리 이상 전부 표시 · rank≥2 는 남의 팀 대신 위임 · 진행 중 목록·종료
8. 감사로그 이전→이후 160자(폰 100자)까지 그대로, 넘으면 …+호버
- 확인: 로컬 병렬 3,517 pass · deploy 런 40311084523 잡 5 success · 3사 SHA `c8f12fc5` · `/login` 200 · 배포 뒤 production.ERROR 0(ssancarerp 15:56 PDOException 은 내 읽기 프로브) · 3사 `schedule:list` 에 `arrived-unpaid-weekly` 1건.
