# Architecture diagrams

Colours: **blue** = existing, **green** = new in the Docker environment, **yellow** = optional, **grey dashed** = future,
not built, **red** = retired. GitHub and VS Code (with a Mermaid extension) show these as pictures. Picture versions (SVG and PNG) are in
`docs/images/diagrams`. After changing a diagram here, make them again with
`node scripts/docs/render-diagrams.mjs <folder where mermaid is installed>` (`npm install mermaid@11` in any empty folder).

## 1. Original system (Node.js, retired)

![Original system (Node.js, retired)](images/diagrams/01-original-system-node-js-retired.svg)

```mermaid
flowchart LR
  U[Browser]:::old --> V[Vercel<br/>React files]:::old
  V -->|/api, /files| N[Render<br/>one Node.js server<br/>API and timers]:::old
  N --> M[(Aiven MySQL)]:::old
  N --> B[Brevo email]:::old
  N --> F[Server disk<br/>lost on every deploy]:::old
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 2. Current daily system (XAMPP and Laravel)

![Current daily system (XAMPP and Laravel)](images/diagrams/02-current-daily-system-xampp-and-laravel.svg)

```mermaid
flowchart LR
  U[Browser<br/>http://localhost]:::now --> A[XAMPP Apache]:::now --> V[Vite server<br/>React]:::now
  V -->|/api, /files| P[PHP server<br/>one request at a time]:::now
  P --> M[(MySQL 8<br/>conference_cms_local)]:::now
  P --> F[Local files]:::now
  W[Email worker]:::now --> M
  S[Scheduler]:::now --> M
  W --> B[Brevo<br/>approved addresses only]:::now
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 3. Scalable environment (Docker)

![Scalable environment (Docker)](images/diagrams/03-scalable-environment-docker.svg)

```mermaid
flowchart TB
  U[Browser<br/>http://localhost:8080]:::now --> G
  subgraph D[Docker, one computer]
    G[nginx gateway<br/>React files, load balancing]:::new
    subgraph P[Private network, no internet access]
      A1[PHP-FPM copy 1]:::new
      A2[PHP-FPM copy 2]:::new
      A3[copy 3 or 4]:::opt
      W[Email worker]:::new
      S[Scheduler]:::new
      M[(MySQL 8)]:::new
      R[(Redis<br/>rate limits)]:::new
      O[(S3 file storage)]:::new
      C[Mail catcher]:::new
      X[Prometheus and Grafana]:::opt
    end
  end
  G --> A1 & A2
  G -.-> A3
  A1 & A2 --> M & R & O
  W --> M & C
  S --> M
  X -.-> G
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 4. One request, step by step

![One request, step by step](images/diagrams/04-one-request-step-by-step.svg)

```mermaid
sequenceDiagram
  participant B as Browser
  participant N as nginx gateway
  participant P as PHP-FPM copy
  participant R as Redis
  participant M as MySQL
  B->>N: GET /convenor
  N-->>B: index.html (React)
  B->>N: GET /api/conferences/:id/submissions + session cookie
  N->>P: FastCGI, with the real client address
  P->>P: check origin (write requests)
  opt Sign-in, password and upload routes
    P->>R: count this request
    R-->>P: within the limit?
  end
  P->>M: session, role in this conference, data
  M-->>P: rows
  P-->>B: JSON
```

## 5. Load balancing

![Load balancing](images/diagrams/05-load-balancing.svg)

```mermaid
flowchart LR
  Q[Request] --> N[nginx]:::new
  N -->|takes turns| A1[Copy 1]:::new
  N -->|takes turns| A2[Copy 2]:::new
  N --> X{Copy cannot be reached?}
  X -->|connection never opened, or a read request| T[Try the other copy]:::new
  X -->|a write was already sent| E[Report an error<br/>never send it twice]:::new
  Z[Docker name service] -->|list of running copies<br/>every 5 seconds| N
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 6. Sign-in works on every copy

![Sign-in works on every copy](images/diagrams/06-sign-in-works-on-every-copy.svg)

```mermaid
sequenceDiagram
  participant B as Browser
  participant A as Copy 1
  participant C as Copy 2
  participant M as MySQL
  B->>A: sign in (email, password, role, conference)
  A->>M: store SHA-256 of a random session token
  A-->>B: cookie: HttpOnly, SameSite=Lax (Secure with https)
  B->>C: next request, same cookie
  C->>M: look up the hash, check expiry and role
  M-->>C: valid
  C-->>B: answer
  Note over A,C: Copies keep nothing themselves, so any copy can answer
```

## 7. Redis: shared limits

![Redis: shared limits](images/diagrams/07-redis-shared-limits.svg)

```mermaid
flowchart TB
  Q[Sign-in, password reset, upload...] --> P[Any PHP copy]:::new
  P -->|add 1, expires with the window| R[(Redis counter)]:::new
  R --> L{Over the limit?}
  L -->|yes| N[429 Too many attempts]:::new
  L -->|no| Y[Continue]:::new
  P -. Redis unreachable .-> F[Each copy counts by itself<br/>limits stay on]:::new
  K[Page data is not cached in Redis:<br/>it would not be faster and could show old data]:::future
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 8. Database access

![Database access](images/diagrams/08-database-access.svg)

```mermaid
flowchart LR
  A[PHP copies, worker, scheduler]:::new -->|account without table rights<br/>audit log: add only| M[(MySQL 8<br/>71 tables)]:::new
  M --> T[14 triggers<br/>status rules, overlaps, history]:::new
  M --> K[Foreign keys and unique keys<br/>no double registration]:::new
  A -->|transactions and row locks| M
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 9. Email queue and workers

![Email queue and workers](images/diagrams/09-email-queue-and-workers.svg)

```mermaid
flowchart LR
  P[PHP copy]:::new -->|same transaction<br/>as the change| Q[(email_logs<br/>queued)]:::new
  Q -->|FOR UPDATE SKIP LOCKED| W1[Worker]:::new
  Q -.-> W2[More workers]:::opt
  W1 --> S{Sent?}
  S -->|yes| D[sent]:::new
  S -->|temporary problem| R[try again later,<br/>longer each time]:::new --> Q
  S -->|final problem| F[failed, shown in the email log]:::new
  H[Scheduler] -->|stuck for 10 minutes| Q
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 10. Who can receive email

![Who can receive email](images/diagrams/10-who-can-receive-email.svg)

```mermaid
flowchart LR
  W[Email worker] --> G{Recipient and<br/>database allowed?}
  G -->|no| X[Not sent]
  G -->|yes| L{Daily limit<br/>300}
  L -->|reached| T[Waits until tomorrow]
  L -->|free| M{Environment}
  M -->|XAMPP| B[Brevo<br/>approved addresses]:::now
  M -->|Docker| C[Mail catcher<br/>localhost:8025]:::new
  M -->|Production| P[Brevo<br/>verified domain]:::future
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 11. Uploaded files

![Uploaded files](images/diagrams/11-uploaded-files.svg)

```mermaid
flowchart LR
  U[Browser] -->|upload| P[Any PHP copy<br/>type, size, remove author data]:::new
  P -->|signed request| S[(S3 storage<br/>private bucket)]:::new
  U -->|download| Q[Any PHP copy<br/>permission check]:::new --> S
  X[Direct access] -->|403| S
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 12. Monitoring (optional)

![Monitoring (optional)](images/diagrams/12-monitoring-optional.svg)

```mermaid
flowchart LR
  N[nginx request times]:::opt --> L[Log exporter]:::opt --> P[Prometheus]:::opt
  F[PHP-FPM of every copy]:::opt --> P
  R[Redis]:::opt --> P
  M[MySQL]:::opt --> P
  C[CPU and memory]:::opt --> P
  P --> G[Grafana<br/>localhost:3000]:::opt
  Q[(Email queue)]:::opt --> G
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 13. Backup and recovery

![Backup and recovery](images/diagrams/13-backup-and-recovery.svg)

```mermaid
flowchart LR
  M[(MySQL)]:::new -->|consistent dump| B[Backup folder<br/>database, files, checksums]:::new
  S[(File storage)]:::new --> B
  B -->|check checksums| R[Restore]:::new --> M
  R --> S
  B -. copy yourself .-> E[External disk or cloud]:::future
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 14. Future production (not built)

![Future production (not built)](images/diagrams/14-future-production-not-built.svg)

```mermaid
flowchart TB
  U[Visitors] --> C[CDN and https]:::future --> L[Load balancer]:::future
  L --> S1[Server 1<br/>same image]:::future
  L --> S2[Server 2<br/>same image]:::future
  S1 & S2 --> M[(Managed MySQL<br/>with standby)]:::future
  S1 & S2 --> R[(Managed Redis)]:::future
  S1 & S2 --> O[(S3 or R2 storage)]:::future
  W[Worker and one scheduler]:::future --> M
  W --> B[Brevo, verified domain]:::future
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
  classDef opt fill:#fef9c3,stroke:#a16207,color:#0f172a
  classDef future fill:#f1f5f9,stroke:#64748b,color:#0f172a,stroke-dasharray:5 4
  classDef old fill:#fee2e2,stroke:#b91c1c,color:#0f172a
```

## 15. Before and after

![Before and after](images/diagrams/15-before-and-after.svg)

```mermaid
flowchart LR
  subgraph B["Before: XAMPP, about 20 requests per second"]
    direction TB
    B1[Apache]:::now --> B2[Vite development server]:::now --> B3[One PHP process<br/>one request at a time]:::now --> B4[(MySQL)]:::now
  end
  subgraph A["After: Docker, 398 requests per second"]
    direction TB
    A1[nginx<br/>React files, load balancing]:::new --> A2[PHP-FPM copy 1<br/>8 processes]:::new & A3[PHP-FPM copy 2<br/>8 processes]:::new
    A2 & A3 --> A4[(MySQL)]:::new
    A2 & A3 --> A5[(Redis)]:::new
    A2 & A3 --> A6[(S3 files)]:::new
  end
  B ~~~ A
  classDef now fill:#dbeafe,stroke:#1d4ed8,color:#0f172a
  classDef new fill:#dcfce7,stroke:#15803d,color:#0f172a
```
