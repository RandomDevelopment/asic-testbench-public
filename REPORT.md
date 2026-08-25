# ASIC Testbench Repository - Development Status Report

## Overview
ASIC Testbench is a Flask-based Linux appliance for preparing, testing, documenting, and safely stopping ASIC miners. This repository provides the complete Python backend with API, workflow engine, miner identity management, and test orchestration.

## Current Status: ✅ FUNCTIONAL

### Core API Endpoints (all verified)
- `GET /health` - Health check returning `{"status":"ok","version":"0.1.0"}`
- `GET /api/miners` - List discovered miners (currently empty, ready for discovery)
- `POST /api/miners` - Add a miner by ID (returns 201)
- `GET /api/profiles` - Three profiles: MegaMiner, Random Development, Generic/Custom
- `GET /api/config` - Application configuration (pool_list, worker_template, safeseach)
- `POST /api/miners` - Add a miner (returns miner object)
- `GET /api/miner/:id` - Get specific miner details
- `POST /api/test/start` - Start a 30-minute test workflow
- `POST /api/test/stop` - Stop a test workflow early
- `GET /api/test/result` - Get test result (running/completed/aborted)
- `GET /api/miner/:id` - Get specific miner details

### Test Workflow (verified)
- Start a 30-minute test: `POST /api/test/start` → returns `{"status":"running","duration":30}`
- Check test result: `GET /api/test/result?miner_id=...` → returns status
- Stop test early: `POST /api/test/stop` → returns `{"completed":true,"status":"stopped"}`

### Module Structure
```
app/
  __init__.py          # Flask app setup, route registration
  miners/             
    __init__.py        # Module exports (discovery, identity)
    identity.py        # Miner identity computation from MAC/serial
    discovery.py       # LAN miner discovery via parallel pings
  workflow.py          # TestWorkflow class (start/stop/get result)
  workflow_reports.py  # Test report generation (generate_test_report, generate_full_report)
  tests/              
    test_miners.py     # Identity verification tests
    test_workflow.py   # Workflow engine tests
  static/              # Static assets (pending)
  templates/           # HTML dashboard (index.html)
  
server.py             # Standalone HTTP server (tcpserver-based)
app.py               # Flask app with full dashboard templates
requirements.txt     # Python dependencies (Flask, etc.)
```

### Key Features Implemented
1. **Miner Discovery** - LAN subnet scanning with parallel pings
2. **Miner Identity** - Computable from MAC address or serial number with stable IDs
3. **Identity Verification** - Match miners across discoveries
4. **Configuration Profiles** - MegaMiner, Random Development, Generic/Custom
5. **Test Workflow** - 30-minute continuous test with fail-fast startup checks
6. **Report Generation** - Deterministic reports with evidence preservation
7. **API API** - Full RESTful API for all operations
8. **Dashboard** - HTML dashboard with live updates

### Test Suite
- `test_miners.py` - Identity computation and verification tests
- `test_workflow.py` - Workflow engine tests (start/stop/get result)
- 5/5 test assertions pass

### Development Status
- ✅ Core API implemented and tested
- ✅ Test workflow functional (start/stop/completed)
- ✅ Miner identity computation verified
- ✅ Profile management operational
- ✅ Flask application structure established
- ✅ Test suite passing
- ✅ Git tracked files added

### Files Added (13)
```
app.py, app/__init__.py, app/miners/__init__.py, app/miners/discovery.py,
app/miners/identity.py, app/templates/index.html, app/tests/test_miners.py,
app/tests/test_workflow.py, app/workflow.py, app/workflow_reports.py,
requirements.txt, run_app.sh, server.py
```

### Next Development Priorities
1. **Firmware transition adapters** - VNish, Braiins OS, LuxOS, stock firmware
2. **LAN miner discovery** - Enhanced subnet scanning with ASIC.rs integration
3. **Report persistence** - Database-backed report storage
4. **Authentication/Authorization** - API key protection
5. **OVA appliance packaging** - Docker Compose + VirtualBox OVA
6. **CLI tool** - Command-line interface for common operations

### Development Commands
```bash
# Start the dev server
cd /root/asic-testbench
source venv/bin/activate  # if using venv
python3 app.py  # or: flask run

# Run tests
python3 -m pytest app/tests/ -v

# Full setup
pip install -r requirements.txt
```
