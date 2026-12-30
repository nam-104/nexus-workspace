-- =============================================================================
-- NEXUS WORKSPACE - CORE & IDENTITY DATABASE SCHEMA (PostgreSQL)
-- Multi-Tenant SaaS with Row-Level Security (RLS) & RBAC Data Scope
--
-- Conventions
--   * Tenant-owned tables use `id UUID PRIMARY KEY` (Eloquent friendly) plus
--     `UNIQUE (tenant_id, id)` so child tables can use composite foreign keys
--     (tenant_id, x_id) and can never point at another tenant's row.
--   * Soft-deleted tables carry `deleted_at`; business-key uniqueness is a
--     partial unique index `WHERE deleted_at IS NULL`.
-- =============================================================================

-- 1. TENANTS TABLE
CREATE TABLE tenants (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    name VARCHAR(255) NOT NULL,
    slug VARCHAR(100) NOT NULL UNIQUE,
    status VARCHAR(50) NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'SUSPENDED', 'PENDING', 'EXPIRED')),
    plan_code VARCHAR(50) NOT NULL DEFAULT 'STARTER',
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- 2. USERS TABLE (Global System Identity)
CREATE TABLE users (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    avatar_url TEXT,
    status VARCHAR(50) NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'INACTIVE', 'BLOCKED')),
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- P2-05: when the person chose a password. NULL: the account was made for an invitation and nobody knows its password.
    password_set_at TIMESTAMP(6) WITH TIME ZONE
);

-- Member search (GET /members): ilike '%text%' on a name or an e-mail address uses these trigram indexes.
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE INDEX idx_users_full_name_trgm ON users USING gin (full_name gin_trgm_ops);
CREATE INDEX idx_users_email_trgm ON users USING gin (email gin_trgm_ops);

-- 3. DEPARTMENTS TABLE (Tenant-Scoped Tree Structure)
CREATE TABLE departments (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    parent_id UUID,
    name VARCHAR(255) NOT NULL,
    code VARCHAR(50) NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_departments_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_departments_parent FOREIGN KEY (tenant_id, parent_id) REFERENCES departments(tenant_id, id)
);
CREATE UNIQUE INDEX uq_departments_code ON departments (tenant_id, code) WHERE deleted_at IS NULL;
CREATE INDEX idx_departments_tenant_parent ON departments (tenant_id, parent_id);

-- 3b. POSITIONS TABLE (Tenant-Scoped job titles; an employee holds at most one)
CREATE TABLE positions (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    code VARCHAR(50) NOT NULL,
    level SMALLINT NOT NULL DEFAULT 1 CHECK (level BETWEEN 1 AND 99),
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_positions_tenant_id_id UNIQUE (tenant_id, id)
);
CREATE UNIQUE INDEX uq_positions_code ON positions (tenant_id, code) WHERE deleted_at IS NULL;

-- 4. EMPLOYEES TABLE (Tenant-Scoped HR Profile)
CREATE TABLE employees (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    user_id UUID REFERENCES users(id) ON DELETE SET NULL, -- back-reference only; source of truth is tenant_users.employee_id
    department_id UUID,
    position_id UUID,
    employee_code VARCHAR(50) NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    phone VARCHAR(50),
    status VARCHAR(50) NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'LEAVE', 'TERMINATED')),
    joined_date DATE,
    -- Confidential (P2-03): ciphertext written by the application (v<key version>:<base64>), never a plain value.
    salary TEXT,
    contract TEXT,
    national_id TEXT,
    national_id_index VARCHAR(80), -- blind index (HMAC) of the national id, exact lookup and uniqueness only
    date_of_birth TEXT,
    address TEXT,
    bank_account TEXT,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_employees_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_employees_department FOREIGN KEY (tenant_id, department_id) REFERENCES departments(tenant_id, id),
    CONSTRAINT fk_employees_position FOREIGN KEY (tenant_id, position_id) REFERENCES positions(tenant_id, id)
);
CREATE UNIQUE INDEX uq_employees_code ON employees (tenant_id, employee_code) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX uq_employees_email ON employees (tenant_id, lower(email)) WHERE deleted_at IS NULL;
CREATE UNIQUE INDEX uq_employees_national_id ON employees (tenant_id, national_id_index) WHERE deleted_at IS NULL AND national_id_index IS NOT NULL;
CREATE INDEX idx_employees_tenant_department ON employees (tenant_id, department_id);
CREATE INDEX idx_employees_tenant_position ON employees (tenant_id, position_id);
CREATE INDEX idx_employees_user ON employees (user_id);
CREATE UNIQUE INDEX uq_employees_user ON employees (tenant_id, user_id) WHERE deleted_at IS NULL AND user_id IS NOT NULL;

-- 4a. TEAMS TABLES (P2-04: a team belongs to one department; an employee can be in many teams, of any department)
CREATE TABLE teams (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    department_id UUID NOT NULL,
    name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_teams_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_teams_department FOREIGN KEY (tenant_id, department_id) REFERENCES departments(tenant_id, id)
);
CREATE UNIQUE INDEX uq_teams_name ON teams (tenant_id, department_id, lower(name)) WHERE deleted_at IS NULL;
CREATE INDEX idx_teams_tenant_department ON teams (tenant_id, department_id);

CREATE TABLE team_members (
    tenant_id UUID NOT NULL,
    team_id UUID NOT NULL,
    employee_id UUID NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, team_id, employee_id),
    CONSTRAINT fk_team_members_team FOREIGN KEY (tenant_id, team_id) REFERENCES teams(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_team_members_employee FOREIGN KEY (tenant_id, employee_id) REFERENCES employees(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_team_members_tenant_employee ON team_members (tenant_id, employee_id);

-- 4b. PLATFORM_ADMINS TABLE (who may use /admin/*; rows are added and removed by artisan as the super-admin role only)
CREATE TABLE platform_admins (
    user_id UUID PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
    created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON platform_admins FROM nexus_app;

-- 4c. FAILED_JOBS TABLE (failed queue jobs of any workspace or none; the worker may only add a row, an operator reads and retries as the super-admin role)
CREATE TABLE failed_jobs (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    uuid VARCHAR(255) NOT NULL UNIQUE,
    connection TEXT NOT NULL,
    queue TEXT NOT NULL,
    payload TEXT NOT NULL,
    exception TEXT NOT NULL,
    failed_at TIMESTAMPTZ(0) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
REVOKE SELECT, UPDATE, DELETE, TRUNCATE ON failed_jobs FROM nexus_app;

-- 5. TENANT_USERS TABLE (Membership Link & Lifecycle)
CREATE TABLE tenant_users (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    employee_id UUID,
    status VARCHAR(50) NOT NULL DEFAULT 'INVITED' CHECK (status IN ('INVITED', 'ACTIVE', 'SUSPENDED')),
    is_owner BOOLEAN NOT NULL DEFAULT FALSE,
    -- P2-07: why the member is suspended when the offboarding did it (NULL: not decided by the offboarding).
    suspension_reason VARCHAR(30),
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT chk_tenant_users_suspension_reason CHECK (suspension_reason IS NULL OR (status = 'SUSPENDED' AND suspension_reason IN ('EMPLOYEE_TERMINATED'))),
    CONSTRAINT uq_tenant_users_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_tenant_users_employee FOREIGN KEY (tenant_id, employee_id) REFERENCES employees(tenant_id, id)
);
CREATE UNIQUE INDEX uq_tenant_user ON tenant_users (tenant_id, user_id) WHERE deleted_at IS NULL;
-- P2-06: one member, one employee record; employees.user_id mirrors it and both are written in one transaction.
CREATE UNIQUE INDEX uq_tenant_users_employee ON tenant_users (tenant_id, employee_id) WHERE deleted_at IS NULL AND employee_id IS NOT NULL;
CREATE INDEX idx_tenant_users_user ON tenant_users (user_id);
CREATE INDEX idx_tenant_users_tenant_employee ON tenant_users (tenant_id, employee_id);

-- 6. ROLES TABLE
CREATE TABLE roles (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(100) NOT NULL,
    is_system BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_roles_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_roles_code UNIQUE (tenant_id, code)
);

-- 7. PERMISSIONS TABLE (Global Master List)
CREATE TABLE permissions (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    module VARCHAR(50) NOT NULL, -- employee, project, task, etc.
    action VARCHAR(100) NOT NULL UNIQUE, -- employee.view, task.create, etc.
    description TEXT,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deprecated_at TIMESTAMP(6) WITH TIME ZONE -- set when the code left PermissionCatalog (P1-10); never deleted silently
);
-- A copy of PermissionCatalog written by authorization:sync-permissions; the application role only reads it.
REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON TABLE permissions FROM nexus_app;

-- 8. ROLE_PERMISSIONS TABLE (Binding Role + Permission + Data Scope)
CREATE TABLE role_permissions (
    tenant_id UUID NOT NULL,
    role_id UUID NOT NULL,
    permission_id UUID NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
    data_scope VARCHAR(50) NOT NULL DEFAULT 'OWN' CHECK (data_scope IN ('OWN', 'PARTICIPANT', 'TEAM', 'DEPARTMENT', 'TENANT')),
    PRIMARY KEY (tenant_id, role_id, permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (tenant_id, role_id) REFERENCES roles(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_role_permissions_permission ON role_permissions (permission_id);

-- 9. USER_ROLES TABLE
CREATE TABLE user_roles (
    tenant_id UUID NOT NULL,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role_id UUID NOT NULL,
    PRIMARY KEY (tenant_id, user_id, role_id),
    CONSTRAINT fk_user_roles_role FOREIGN KEY (tenant_id, role_id) REFERENCES roles(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_user_roles_tenant_role ON user_roles (tenant_id, role_id);
CREATE INDEX idx_user_roles_user ON user_roles (user_id);

-- 9a. WORKSPACES (P3-01): a group of projects inside a tenant; its members are what the PARTICIPANT scope reads.
-- workspace_members points at tenant_users(tenant_id, id): uq_tenant_user is partial, so (tenant_id, user_id) cannot be a
-- foreign key target. Rows of workspace_members are hard-deleted, like team_members.
CREATE TABLE workspaces (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    created_by UUID REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_workspaces_tenant_id_id UNIQUE (tenant_id, id)
);
CREATE UNIQUE INDEX uq_workspaces_code ON workspaces (tenant_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX idx_workspaces_created_by ON workspaces (created_by);

CREATE TABLE workspace_members (
    tenant_id UUID NOT NULL,
    workspace_id UUID NOT NULL,
    tenant_user_id UUID NOT NULL,
    role VARCHAR(20) NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, workspace_id, tenant_user_id),
    CONSTRAINT chk_workspace_members_role CHECK (role IN ('OWNER', 'MEMBER', 'VIEWER')),
    CONSTRAINT fk_workspace_members_workspace FOREIGN KEY (tenant_id, workspace_id) REFERENCES workspaces(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_workspace_members_member FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_workspace_members_tenant_member ON workspace_members (tenant_id, tenant_user_id);

-- 9c. PROJECTS (P3-02): each in one project workspace. The code is unique in the tenant among live projects (the prefix of
-- task keys); an archived project keeps what it goes back to in status_before_archive. A workspace that holds a project,
-- soft-deleted or not, cannot be deleted. project_members points at tenant_users like workspace_members; that a member
-- of a project is a member of its workspace is the API's rule. Rows of project_members are hard-deleted.
CREATE TABLE projects (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    workspace_id UUID NOT NULL,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    status VARCHAR(20) NOT NULL DEFAULT 'PLANNED',
    status_before_archive VARCHAR(20),
    created_by UUID REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_projects_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_projects_workspace FOREIGN KEY (tenant_id, workspace_id) REFERENCES workspaces(tenant_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_projects_status CHECK (status IN ('PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED')),
    CONSTRAINT chk_projects_status_before_archive CHECK (
        (status = 'ARCHIVED' AND status_before_archive IS NOT NULL AND status_before_archive IN ('PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED'))
        OR (status <> 'ARCHIVED' AND status_before_archive IS NULL)
    )
);
CREATE UNIQUE INDEX uq_projects_code ON projects (tenant_id, lower(code)) WHERE deleted_at IS NULL;
CREATE INDEX idx_projects_tenant_workspace ON projects (tenant_id, workspace_id);
CREATE INDEX idx_projects_created_by ON projects (created_by);

CREATE TABLE project_members (
    tenant_id UUID NOT NULL,
    project_id UUID NOT NULL,
    tenant_user_id UUID NOT NULL,
    role VARCHAR(20) NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, project_id, tenant_user_id),
    CONSTRAINT chk_project_members_role CHECK (role IN ('MANAGER', 'MEMBER', 'VIEWER')),
    CONSTRAINT fk_project_members_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_project_members_member FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_project_members_tenant_member ON project_members (tenant_id, tenant_user_id);

-- 9d. TASKS (P3-03): each in one project, numbered in it (projects.next_task_number, taken under the project's row lock,
-- never given again); code is "<project code>-<number>", kept for search, and only the number is unique (per project).
-- A subtask is in the project of its parent (the foreign key names the project); one level only is the API's rule. The
-- assignee is a tenant membership, cleared alone when that row goes. task_labels carries the project, so a task gets
-- labels of its own project only. Tasks are soft-deleted; labels and task_labels are hard-deleted.
ALTER TABLE projects ADD COLUMN next_task_number INTEGER NOT NULL DEFAULT 1;
ALTER TABLE projects ADD CONSTRAINT chk_projects_next_task_number CHECK (next_task_number > 0);

CREATE TABLE tasks (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    parent_task_id UUID,
    number INTEGER NOT NULL,
    code VARCHAR(70) NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT,
    status VARCHAR(20) NOT NULL DEFAULT 'TODO',
    priority VARCHAR(20) NOT NULL DEFAULT 'MEDIUM',
    due_date DATE,
    assignee_tenant_user_id UUID,
    created_by UUID REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_tasks_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_tasks_tenant_project_id UNIQUE (tenant_id, project_id, id),
    CONSTRAINT uq_tasks_number UNIQUE (tenant_id, project_id, number),
    CONSTRAINT fk_tasks_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_tasks_parent FOREIGN KEY (tenant_id, project_id, parent_task_id) REFERENCES tasks(tenant_id, project_id, id),
    CONSTRAINT fk_tasks_assignee FOREIGN KEY (tenant_id, assignee_tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE SET NULL (assignee_tenant_user_id),
    CONSTRAINT chk_tasks_status CHECK (status IN ('TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED')),
    CONSTRAINT chk_tasks_priority CHECK (priority IN ('LOW', 'MEDIUM', 'HIGH', 'URGENT')),
    CONSTRAINT chk_tasks_number CHECK (number > 0),
    CONSTRAINT chk_tasks_not_own_parent CHECK (parent_task_id IS NULL OR parent_task_id <> id)
);
CREATE INDEX idx_tasks_tenant_project_status ON tasks (tenant_id, project_id, status);
CREATE INDEX idx_tasks_parent ON tasks (tenant_id, project_id, parent_task_id);
CREATE INDEX idx_tasks_tenant_assignee ON tasks (tenant_id, assignee_tenant_user_id);
CREATE INDEX idx_tasks_created_by ON tasks (created_by);
-- No trigram index for filter[q] (ILIKE on title and code): ILIKE is not LEAKPROOF, so under RLS it is never used (P3-03, backlog).

CREATE TABLE project_labels (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    name VARCHAR(50) NOT NULL,
    color VARCHAR(7) NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_project_labels_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_project_labels_tenant_project_id UNIQUE (tenant_id, project_id, id),
    CONSTRAINT fk_project_labels_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_project_labels_color CHECK (color ~ '^#[0-9A-F]{6}$')
);
CREATE UNIQUE INDEX uq_project_labels_name ON project_labels (tenant_id, project_id, lower(name));

CREATE TABLE task_labels (
    tenant_id UUID NOT NULL,
    project_id UUID NOT NULL,
    task_id UUID NOT NULL,
    label_id UUID NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, task_id, label_id),
    CONSTRAINT fk_task_labels_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_task_labels_label FOREIGN KEY (tenant_id, project_id, label_id) REFERENCES project_labels(tenant_id, project_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_task_labels_label ON task_labels (tenant_id, project_id, label_id);
CREATE INDEX idx_task_labels_task ON task_labels (tenant_id, project_id, task_id);

-- 9e. PROJECT_COLUMNS (P3-04): the Kanban board of a project. A column stands for one status, a status may have several
-- columns; the foreign key from tasks names the status, so a task is always in a column of its own project and status.
-- tasks.position orders the live cards of a column in steps of 1024; board_version moves on when the card changes its place.
CREATE TABLE project_columns (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    name VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL,
    position INTEGER NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_project_columns_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_project_columns_status UNIQUE (tenant_id, project_id, id, status),
    CONSTRAINT uq_project_columns_position UNIQUE (tenant_id, project_id, position) DEFERRABLE INITIALLY IMMEDIATE,
    CONSTRAINT fk_project_columns_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_project_columns_status CHECK (status IN ('TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED')),
    CONSTRAINT chk_project_columns_position CHECK (position > 0)
);
CREATE UNIQUE INDEX uq_project_columns_name ON project_columns (tenant_id, project_id, lower(name));

ALTER TABLE tasks ADD COLUMN column_id UUID NOT NULL;
ALTER TABLE tasks ADD COLUMN position BIGINT NOT NULL;
ALTER TABLE tasks ADD COLUMN board_version INTEGER NOT NULL DEFAULT 1;
ALTER TABLE tasks ADD CONSTRAINT chk_tasks_position CHECK (position > 0);
ALTER TABLE tasks ADD CONSTRAINT chk_tasks_board_version CHECK (board_version > 0);
ALTER TABLE tasks ADD CONSTRAINT fk_tasks_column FOREIGN KEY (tenant_id, project_id, column_id, status) REFERENCES project_columns(tenant_id, project_id, id, status);
CREATE UNIQUE INDEX uq_tasks_board_position ON tasks (tenant_id, project_id, column_id, position) WHERE deleted_at IS NULL;
CREATE INDEX idx_tasks_column ON tasks (tenant_id, project_id, column_id, status);

-- 9f. SPRINTS (P3-05): one ACTIVE sprint per project, and the days (both ends included) of the sprints not completed never
-- overlap. tasks.sprint_id is null in the backlog and names the project, so a task is only in a sprint of its own project.
-- sprint_task_events is what the burndown adds up; the application only adds rows (UPDATE and DELETE are revoked).
CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TABLE sprints (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    name VARCHAR(100) NOT NULL,
    goal TEXT,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'PLANNED',
    started_at TIMESTAMP(6) WITH TIME ZONE,
    completed_at TIMESTAMP(6) WITH TIME ZONE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_sprints_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_sprints_tenant_project_id UNIQUE (tenant_id, project_id, id),
    CONSTRAINT fk_sprints_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_sprints_status CHECK (status IN ('PLANNED', 'ACTIVE', 'COMPLETED')),
    CONSTRAINT chk_sprints_dates CHECK (end_date >= start_date),
    CONSTRAINT chk_sprints_started_at CHECK ((status = 'PLANNED') = (started_at IS NULL)),
    CONSTRAINT chk_sprints_completed_at CHECK ((status = 'COMPLETED') = (completed_at IS NOT NULL)),
    CONSTRAINT ex_sprints_dates EXCLUDE USING gist (tenant_id WITH =, project_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE (status <> 'COMPLETED')
);
CREATE UNIQUE INDEX uq_sprints_active ON sprints (tenant_id, project_id) WHERE status = 'ACTIVE';

ALTER TABLE tasks ADD COLUMN sprint_id UUID;
ALTER TABLE tasks ADD CONSTRAINT fk_tasks_sprint FOREIGN KEY (tenant_id, project_id, sprint_id) REFERENCES sprints(tenant_id, project_id, id) ON DELETE SET NULL (sprint_id);
CREATE INDEX idx_tasks_sprint ON tasks (tenant_id, project_id, sprint_id);

CREATE TABLE sprint_task_events (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    sprint_id UUID NOT NULL,
    task_id UUID NOT NULL,
    total_delta SMALLINT NOT NULL,
    remaining_delta SMALLINT NOT NULL,
    occurred_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sprint_task_events_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_sprint_task_events_sprint FOREIGN KEY (tenant_id, project_id, sprint_id) REFERENCES sprints(tenant_id, project_id, id),
    CONSTRAINT fk_sprint_task_events_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id),
    CONSTRAINT chk_sprint_task_events_deltas CHECK ((total_delta, remaining_delta) IN ((1, 1), (1, 0), (-1, -1), (-1, 0), (0, 1), (0, -1)))
);
CREATE INDEX idx_sprint_task_events_sprint ON sprint_task_events (tenant_id, project_id, sprint_id, occurred_at);
CREATE INDEX idx_sprint_task_events_task ON sprint_task_events (tenant_id, project_id, task_id);

-- 9g. COMMENTS (P3-06) on a task, or on a project itself (task_id null). body is the Markdown as written; the HTML is made and
-- cleaned when it is read. The keys to the task and to the parent are apart: a composite key with a null column checks nothing.
CREATE TABLE comments (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    task_id UUID,
    parent_comment_id UUID,
    body TEXT NOT NULL,
    created_by UUID REFERENCES users(id) ON DELETE SET NULL,
    edited_at TIMESTAMP(6) WITH TIME ZONE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_comments_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_comments_tenant_project_id UNIQUE (tenant_id, project_id, id),
    CONSTRAINT fk_comments_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_parent FOREIGN KEY (tenant_id, project_id, parent_comment_id) REFERENCES comments(tenant_id, project_id, id),
    CONSTRAINT chk_comments_body CHECK (char_length(body) BETWEEN 1 AND 10000),
    CONSTRAINT chk_comments_not_own_parent CHECK (parent_comment_id IS NULL OR parent_comment_id <> id)
);
CREATE INDEX idx_comments_task ON comments (tenant_id, project_id, task_id, created_at);
CREATE INDEX idx_comments_parent ON comments (tenant_id, project_id, parent_comment_id, created_at);
CREATE INDEX idx_comments_created_by ON comments (created_by);

-- Who is mentioned in a comment, by their tenant membership.
CREATE TABLE comment_mentions (
    tenant_id UUID NOT NULL,
    comment_id UUID NOT NULL,
    tenant_user_id UUID NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, comment_id, tenant_user_id),
    CONSTRAINT fk_comment_mentions_comment FOREIGN KEY (tenant_id, comment_id) REFERENCES comments(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_comment_mentions_tenant_user FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX idx_comment_mentions_tenant_user ON comment_mentions (tenant_id, tenant_user_id);

-- 9h. ACTIVITIES (P3-07): what people did in a project (task_id null) or to a task, for the people of that project; the application
-- only adds rows (UPDATE and DELETE are revoked). An action on many tasks is one row, and one per task that names it (batch_id).
CREATE TABLE activities (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    task_id UUID,
    batch_id UUID,
    actor_id UUID,
    action VARCHAR(100) NOT NULL,
    subject_type VARCHAR(30) NOT NULL,
    subject_id UUID NOT NULL,
    old_values JSONB,
    new_values JSONB,
    occurred_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT uq_activities_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_activities_tenant_project_id UNIQUE (tenant_id, project_id, id),
    CONSTRAINT fk_activities_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_activities_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_activities_batch FOREIGN KEY (tenant_id, project_id, batch_id) REFERENCES activities(tenant_id, project_id, id),
    CONSTRAINT chk_activities_subject_type CHECK (subject_type IN ('project', 'project_column', 'project_label', 'sprint', 'task', 'comment', 'attachment')),
    CONSTRAINT chk_activities_batch CHECK (batch_id IS NULL OR (task_id IS NOT NULL AND batch_id <> id))
);
CREATE INDEX idx_activities_task ON activities (tenant_id, project_id, task_id, occurred_at, id);
CREATE INDEX idx_activities_project ON activities (tenant_id, project_id, occurred_at, id) WHERE batch_id IS NULL;
CREATE INDEX idx_activities_batch ON activities (tenant_id, project_id, batch_id);

-- 9i. ATTACHMENTS (P3-08): files attached to a project (task_id and comment_id null), a task or a comment. The row says what the
-- file is; the file is in the storage of the tenant at storage_path, and goes when the row is soft-deleted.
CREATE TABLE attachments (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    project_id UUID NOT NULL,
    task_id UUID,
    comment_id UUID,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(127) NOT NULL,
    size_bytes BIGINT NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    created_by UUID REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP(6) WITH TIME ZONE,
    CONSTRAINT uq_attachments_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_attachments_storage_path UNIQUE (tenant_id, storage_path),
    CONSTRAINT fk_attachments_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_attachments_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_attachments_comment FOREIGN KEY (tenant_id, project_id, comment_id) REFERENCES comments(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_attachments_name CHECK (original_name <> ''),
    CONSTRAINT chk_attachments_size CHECK (size_bytes > 0)
);
CREATE INDEX idx_attachments_task ON attachments (tenant_id, project_id, task_id, created_at);
CREATE INDEX idx_attachments_comment ON attachments (tenant_id, project_id, comment_id, created_at);
CREATE INDEX idx_attachments_created_by ON attachments (created_by);

-- 9j. NOTIFICATIONS (P3-10): what one member is told, in the app, by email or both; ids only, never a title or a text. Told once per
-- comment (mention) and per due date (due task); an assignment has no such key. email_taken_at is set before sending.
CREATE TABLE notifications (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    tenant_user_id UUID NOT NULL,
    type VARCHAR(30) NOT NULL,
    project_id UUID NOT NULL,
    task_id UUID,
    comment_id UUID,
    due_date DATE,
    actor_id UUID,
    in_app BOOLEAN NOT NULL,
    by_email BOOLEAN NOT NULL,
    read_at TIMESTAMP(6) WITH TIME ZONE,
    email_taken_at TIMESTAMP(6) WITH TIME ZONE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT uq_notifications_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT fk_notifications_tenant_user FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_task FOREIGN KEY (tenant_id, project_id, task_id) REFERENCES tasks(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_comment FOREIGN KEY (tenant_id, project_id, comment_id) REFERENCES comments(tenant_id, project_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_notifications_type CHECK (
        (type = 'task_assigned' AND task_id IS NOT NULL AND comment_id IS NULL AND due_date IS NULL)
        OR (type = 'comment_mentioned' AND comment_id IS NOT NULL AND due_date IS NULL)
        OR (type = 'task_due' AND task_id IS NOT NULL AND comment_id IS NULL AND due_date IS NOT NULL)
    ),
    CONSTRAINT chk_notifications_channel CHECK (in_app OR by_email),
    CONSTRAINT chk_notifications_read CHECK (read_at IS NULL OR in_app),
    CONSTRAINT chk_notifications_email_taken CHECK (email_taken_at IS NULL OR by_email)
);
CREATE UNIQUE INDEX uq_notifications_mention ON notifications (tenant_id, tenant_user_id, comment_id) WHERE type = 'comment_mentioned';
CREATE UNIQUE INDEX uq_notifications_due ON notifications (tenant_id, tenant_user_id, task_id, due_date) WHERE type = 'task_due';
CREATE INDEX idx_notifications_recipient ON notifications (tenant_id, tenant_user_id, created_at, id);
CREATE INDEX idx_notifications_unread ON notifications (tenant_id, tenant_user_id) WHERE in_app AND read_at IS NULL;
CREATE INDEX idx_notifications_email ON notifications (tenant_id, tenant_user_id, created_at) WHERE by_email AND email_taken_at IS NULL;
CREATE INDEX idx_notifications_task ON notifications (tenant_id, project_id, task_id);
CREATE INDEX idx_notifications_comment ON notifications (tenant_id, project_id, comment_id);

-- What a member chose to be told of; a type without a row is on in both channels.
CREATE TABLE notification_preferences (
    tenant_id UUID NOT NULL,
    tenant_user_id UUID NOT NULL,
    type VARCHAR(30) NOT NULL,
    in_app BOOLEAN NOT NULL,
    by_email BOOLEAN NOT NULL,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, tenant_user_id, type),
    CONSTRAINT fk_notification_preferences_tenant_user FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_notification_preferences_type CHECK (type IN ('task_assigned', 'comment_mentioned', 'task_due'))
);

-- 9a. REALTIME CHANNEL KEYS (P3-09): in the names of the channels of the tenant; a new key moves them all, which is how
-- access is taken away (a signature for a channel never expires). Belongs to the Notification module.
CREATE TABLE realtime_channel_keys (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    channel_key UUID NOT NULL DEFAULT gen_random_uuid(),
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_realtime_channel_keys_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_realtime_channel_keys_tenant UNIQUE (tenant_id)
);

-- 9b. INVITATIONS (P2-05): one per invited member, open until accepted or revoked; only the SHA-256 of the token is kept.
-- The roles to give are written to user_roles when the invitation is accepted.
CREATE TABLE invitations (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    tenant_user_id UUID NOT NULL,
    email VARCHAR(255) NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    expires_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
    accepted_at TIMESTAMP(6) WITH TIME ZONE,
    revoked_at TIMESTAMP(6) WITH TIME ZONE,
    invited_by_user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    link_employee_by_email BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_invitations_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT uq_invitations_token_hash UNIQUE (token_hash),
    CONSTRAINT chk_invitations_email CHECK (email = lower(email)),
    CONSTRAINT chk_invitations_token_hash CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    CONSTRAINT chk_invitations_one_end CHECK (accepted_at IS NULL OR revoked_at IS NULL),
    CONSTRAINT fk_invitations_member FOREIGN KEY (tenant_id, tenant_user_id) REFERENCES tenant_users(tenant_id, id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX uq_invitations_open ON invitations (tenant_id, tenant_user_id) WHERE accepted_at IS NULL AND revoked_at IS NULL;
CREATE INDEX idx_invitations_tenant_member ON invitations (tenant_id, tenant_user_id);
CREATE INDEX idx_invitations_invited_by ON invitations (invited_by_user_id);

CREATE TABLE invitation_roles (
    tenant_id UUID NOT NULL,
    invitation_id UUID NOT NULL,
    role_id UUID NOT NULL,
    PRIMARY KEY (tenant_id, invitation_id, role_id),
    CONSTRAINT fk_invitation_roles_invitation FOREIGN KEY (tenant_id, invitation_id) REFERENCES invitations(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_invitation_roles_role FOREIGN KEY (tenant_id, role_id) REFERENCES roles(tenant_id, id) ON DELETE CASCADE
);

-- 9c. IMPORT_JOBS (P2-08): one per file somebody asked to import. file_path points at the upload in the temporary area of the
-- workspace and is cleared as soon as the file has been dealt with (it may hold salaries and ID numbers); errors is the report
-- (at most 500 entries: the row, the column and what is wrong, never a value); one import at a time for a workspace.
CREATE TABLE import_jobs (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    kind VARCHAR(30) NOT NULL,
    mode VARCHAR(10) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    file_path VARCHAR(255),
    total_rows INTEGER,
    created_count INTEGER NOT NULL DEFAULT 0,
    error_count INTEGER NOT NULL DEFAULT 0,
    errors JSONB,
    created_by_user_id UUID REFERENCES users(id) ON DELETE SET NULL,
    started_at TIMESTAMP(6) WITH TIME ZONE,
    finished_at TIMESTAMP(6) WITH TIME ZONE,
    created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_import_jobs_tenant_id_id UNIQUE (tenant_id, id),
    CONSTRAINT chk_import_jobs_kind CHECK (kind IN ('EMPLOYEES')),
    CONSTRAINT chk_import_jobs_mode CHECK (mode IN ('DRY_RUN', 'COMMIT')),
    CONSTRAINT chk_import_jobs_status CHECK (status IN ('PENDING', 'RUNNING', 'SUCCEEDED', 'FAILED')),
    CONSTRAINT chk_import_jobs_counts CHECK ((total_rows IS NULL OR total_rows >= 0) AND created_count >= 0 AND error_count >= 0),
    CONSTRAINT chk_import_jobs_errors CHECK (errors IS NULL OR (jsonb_typeof(errors) = 'array' AND jsonb_array_length(errors) <= 500)),
    CONSTRAINT chk_import_jobs_finished CHECK ((status IN ('SUCCEEDED', 'FAILED')) = (finished_at IS NOT NULL))
);
CREATE UNIQUE INDEX uq_import_jobs_active ON import_jobs (tenant_id, kind) WHERE status IN ('PENDING', 'RUNNING');
CREATE INDEX idx_import_jobs_tenant_created ON import_jobs (tenant_id, created_at DESC);
CREATE INDEX idx_import_jobs_created_by ON import_jobs (created_by_user_id);
CREATE INDEX idx_invitation_roles_tenant_role ON invitation_roles (tenant_id, role_id);

-- =============================================================================
-- POSTGRESQL ROW-LEVEL SECURITY (RLS) POLICIES
-- =============================================================================

-- Enable RLS on Tenant-Aware Tables
ALTER TABLE departments ENABLE ROW LEVEL SECURITY;
ALTER TABLE departments FORCE ROW LEVEL SECURITY;

ALTER TABLE positions ENABLE ROW LEVEL SECURITY;
ALTER TABLE positions FORCE ROW LEVEL SECURITY;

ALTER TABLE employees ENABLE ROW LEVEL SECURITY;
ALTER TABLE employees FORCE ROW LEVEL SECURITY;

ALTER TABLE teams ENABLE ROW LEVEL SECURITY;
ALTER TABLE teams FORCE ROW LEVEL SECURITY;

ALTER TABLE team_members ENABLE ROW LEVEL SECURITY;
ALTER TABLE team_members FORCE ROW LEVEL SECURITY;

ALTER TABLE workspaces ENABLE ROW LEVEL SECURITY;
ALTER TABLE workspaces FORCE ROW LEVEL SECURITY;

ALTER TABLE workspace_members ENABLE ROW LEVEL SECURITY;
ALTER TABLE workspace_members FORCE ROW LEVEL SECURITY;

ALTER TABLE projects ENABLE ROW LEVEL SECURITY;
ALTER TABLE projects FORCE ROW LEVEL SECURITY;

ALTER TABLE project_members ENABLE ROW LEVEL SECURITY;
ALTER TABLE project_members FORCE ROW LEVEL SECURITY;

ALTER TABLE tasks ENABLE ROW LEVEL SECURITY;
ALTER TABLE tasks FORCE ROW LEVEL SECURITY;

ALTER TABLE project_labels ENABLE ROW LEVEL SECURITY;
ALTER TABLE project_labels FORCE ROW LEVEL SECURITY;

ALTER TABLE task_labels ENABLE ROW LEVEL SECURITY;
ALTER TABLE task_labels FORCE ROW LEVEL SECURITY;

ALTER TABLE project_columns ENABLE ROW LEVEL SECURITY;
ALTER TABLE project_columns FORCE ROW LEVEL SECURITY;

ALTER TABLE sprints ENABLE ROW LEVEL SECURITY;
ALTER TABLE sprints FORCE ROW LEVEL SECURITY;

ALTER TABLE sprint_task_events ENABLE ROW LEVEL SECURITY;
ALTER TABLE sprint_task_events FORCE ROW LEVEL SECURITY;

ALTER TABLE comments ENABLE ROW LEVEL SECURITY;
ALTER TABLE comments FORCE ROW LEVEL SECURITY;

ALTER TABLE comment_mentions ENABLE ROW LEVEL SECURITY;
ALTER TABLE comment_mentions FORCE ROW LEVEL SECURITY;

ALTER TABLE activities ENABLE ROW LEVEL SECURITY;
ALTER TABLE activities FORCE ROW LEVEL SECURITY;
ALTER TABLE attachments ENABLE ROW LEVEL SECURITY;
ALTER TABLE attachments FORCE ROW LEVEL SECURITY;

ALTER TABLE notifications ENABLE ROW LEVEL SECURITY;
ALTER TABLE notifications FORCE ROW LEVEL SECURITY;

ALTER TABLE notification_preferences ENABLE ROW LEVEL SECURITY;
ALTER TABLE notification_preferences FORCE ROW LEVEL SECURITY;

ALTER TABLE realtime_channel_keys ENABLE ROW LEVEL SECURITY;
ALTER TABLE realtime_channel_keys FORCE ROW LEVEL SECURITY;

ALTER TABLE tenant_users ENABLE ROW LEVEL SECURITY;
ALTER TABLE tenant_users FORCE ROW LEVEL SECURITY;

ALTER TABLE roles ENABLE ROW LEVEL SECURITY;
ALTER TABLE roles FORCE ROW LEVEL SECURITY;

ALTER TABLE role_permissions ENABLE ROW LEVEL SECURITY;
ALTER TABLE role_permissions FORCE ROW LEVEL SECURITY;

ALTER TABLE user_roles ENABLE ROW LEVEL SECURITY;
ALTER TABLE user_roles FORCE ROW LEVEL SECURITY;

ALTER TABLE invitations ENABLE ROW LEVEL SECURITY;
ALTER TABLE invitations FORCE ROW LEVEL SECURITY;

ALTER TABLE invitation_roles ENABLE ROW LEVEL SECURITY;
ALTER TABLE invitation_roles FORCE ROW LEVEL SECURITY;

ALTER TABLE import_jobs ENABLE ROW LEVEL SECURITY;
ALTER TABLE import_jobs FORCE ROW LEVEL SECURITY;

-- Create RLS Policies using Session Variable
CREATE POLICY tenant_isolation_departments ON departments
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_positions ON positions
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_employees ON employees
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_teams ON teams
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_team_members ON team_members
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_workspaces ON workspaces
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_workspace_members ON workspace_members
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_projects ON projects
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_project_members ON project_members
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_tasks ON tasks
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_project_labels ON project_labels
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_project_columns ON project_columns
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_sprints ON sprints
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_sprint_task_events ON sprint_task_events
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_comments ON comments
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_comment_mentions ON comment_mentions
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_activities ON activities
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_attachments ON attachments
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_notifications ON notifications
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_notification_preferences ON notification_preferences
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_realtime_channel_keys ON realtime_channel_keys
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_task_labels ON task_labels
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_tenant_users ON tenant_users
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_roles ON roles
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_role_permissions ON role_permissions
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_invitations ON invitations
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_invitation_roles ON invitation_roles
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_import_jobs ON import_jobs
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

CREATE POLICY tenant_isolation_user_roles ON user_roles
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

-- =============================================================================
-- LOGIN HELPER: list the tenants a user belongs to (before any tenant context)
--
-- tenant_users is under FORCE RLS, so without app.current_tenant_id a plain
-- SELECT returns nothing. This function exposes only the minimum columns.
-- IMPORTANT: FORCE RLS also applies to the table owner, so the function MUST be
-- owned by a role with BYPASSRLS (e.g. nexus_rls_bypass), otherwise it returns
-- no rows. The application role only gets EXECUTE on it.
-- =============================================================================
CREATE OR REPLACE FUNCTION list_user_tenants(p_user_id UUID)
RETURNS TABLE (
    tenant_id UUID,
    name VARCHAR,
    slug VARCHAR,
    tenant_status VARCHAR,
    membership_status VARCHAR,
    is_owner BOOLEAN
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT t.id, t.name, t.slug, t.status, tu.status, tu.is_owner
    FROM tenant_users tu
    JOIN tenants t ON t.id = tu.tenant_id
    WHERE tu.user_id = p_user_id
      AND tu.deleted_at IS NULL
      AND tu.status IN ('INVITED', 'ACTIVE');
$$;

-- Grants first, then the hand-over to the BYPASSRLS role (roles: docs/database/provisioning.md).
REVOKE ALL ON FUNCTION list_user_tenants(UUID) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION list_user_tenants(UUID) TO nexus_app;
ALTER FUNCTION list_user_tenants(UUID) OWNER TO nexus_rls_bypass;

-- =============================================================================
-- API TOKENS (Laravel Sanctum): mobile devices (P1-08), integrations (P1-09)
-- tokenable is polymorphic (today only users, stored as the alias "user"), so it has no foreign key.
-- A mobile token (tenant_id NULL) belongs to a person and works in every workspace that person belongs to.
-- An integration token (P1-09) belongs to one tenant: its tokenable is the tenant itself, so it keeps working
-- when the person who created it leaves (created_by_user_id only records who made it).
-- =============================================================================
CREATE TABLE personal_access_tokens (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tokenable_type VARCHAR(100) NOT NULL,
    tokenable_id UUID NOT NULL,
    name VARCHAR(255) NOT NULL,
    token VARCHAR(64) NOT NULL,
    abilities TEXT,
    last_used_at TIMESTAMPTZ(6),
    expires_at TIMESTAMPTZ(6),
    created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tenant_id UUID REFERENCES tenants (id) ON DELETE CASCADE,
    created_by_user_id UUID REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT uq_personal_access_tokens_token UNIQUE (token),
    CONSTRAINT chk_personal_access_tokens_owner CHECK (
        (tenant_id IS NULL AND tokenable_type = 'user')
        OR (tenant_id IS NOT NULL AND tokenable_type = 'tenant' AND tokenable_id = tenant_id)
    )
);
CREATE INDEX idx_personal_access_tokens_tokenable ON personal_access_tokens (tokenable_type, tokenable_id);
CREATE INDEX idx_personal_access_tokens_expires ON personal_access_tokens (expires_at);
CREATE INDEX idx_personal_access_tokens_tenant ON personal_access_tokens (tenant_id);
CREATE INDEX idx_personal_access_tokens_created_by ON personal_access_tokens (created_by_user_id);

-- Integration tokens are visible only inside their own tenant; mobile tokens (no tenant) as before.
ALTER TABLE personal_access_tokens ENABLE ROW LEVEL SECURITY;
ALTER TABLE personal_access_tokens FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation_personal_access_tokens ON personal_access_tokens
    USING (tenant_id IS NULL OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

-- Sanctum looks a token up before any tenant is chosen, so the lookup goes through this function, owned by the
-- BYPASSRLS role like list_user_tenants. It can only answer for a SHA-256 value, which nobody can produce
-- without holding the secret.
CREATE OR REPLACE FUNCTION find_personal_access_token(p_token VARCHAR)
RETURNS SETOF personal_access_tokens
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT * FROM personal_access_tokens WHERE token = p_token LIMIT 1;
$$;
REVOKE ALL ON FUNCTION find_personal_access_token(VARCHAR) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION find_personal_access_token(VARCHAR) TO nexus_app;
ALTER FUNCTION find_personal_access_token(VARCHAR) OWNER TO nexus_rls_bypass;

-- Accepting an invitation needs no X-Tenant-ID, so the invitation is found by the SHA-256 of its token through this
-- function, owned by the BYPASSRLS role like the two above (P2-05). It answers for a hash only, never for a tenant.
CREATE OR REPLACE FUNCTION find_invitation_by_token(p_token_hash VARCHAR)
RETURNS TABLE (id UUID, tenant_id UUID, expires_at TIMESTAMPTZ, accepted_at TIMESTAMPTZ, revoked_at TIMESTAMPTZ)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT i.id, i.tenant_id, i.expires_at, i.accepted_at, i.revoked_at
    FROM invitations i
    WHERE i.token_hash = p_token_hash
    LIMIT 1;
$$;
REVOKE ALL ON FUNCTION find_invitation_by_token(VARCHAR) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION find_invitation_by_token(VARCHAR) TO nexus_app;
ALTER FUNCTION find_invitation_by_token(VARCHAR) OWNER TO nexus_rls_bypass;

-- Audit log (P1-12): append-only. The application and super-admin roles lose UPDATE, DELETE and TRUNCATE, and a
-- trigger refuses them for anyone, the owner included. Reading sees only the current tenant's rows; writing must name
-- the current tenant, or NULL when there is none. Retention (P7) drops monthly partitions, never DELETE.
CREATE TABLE audit_logs (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    tenant_id UUID REFERENCES tenants (id),
    actor_id UUID,
    action VARCHAR(100) NOT NULL,
    resource_type VARCHAR(100),
    resource_id VARCHAR(255),
    old_values JSONB,
    new_values JSONB,
    ip_address INET,
    user_agent VARCHAR(1000),
    created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_audit_logs_tenant_created ON audit_logs (tenant_id, created_at DESC);
CREATE INDEX idx_audit_logs_tenant_action ON audit_logs (tenant_id, action);
CREATE INDEX idx_audit_logs_actor ON audit_logs (actor_id);

ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY;
ALTER TABLE audit_logs FORCE ROW LEVEL SECURITY;
CREATE POLICY audit_logs_read ON audit_logs FOR SELECT
    USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);
CREATE POLICY audit_logs_write ON audit_logs FOR INSERT
    WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.current_tenant_id', true), '')::uuid);

REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM nexus_app, nexus_rls_bypass;
REVOKE UPDATE, DELETE, TRUNCATE ON sprint_task_events FROM nexus_app, nexus_rls_bypass;
REVOKE UPDATE, DELETE, TRUNCATE ON activities FROM nexus_app, nexus_rls_bypass;

CREATE OR REPLACE FUNCTION audit_logs_append_only()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs is append-only: % is not allowed', TG_OP USING ERRCODE = '42501';
END;
$$;
CREATE TRIGGER trg_audit_logs_no_change BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only();
CREATE TRIGGER trg_audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_append_only();
