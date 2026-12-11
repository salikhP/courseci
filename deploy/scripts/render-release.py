#!/usr/bin/env python3
"""Render non-secret Kubernetes/host release files; reject unresolved inputs."""
import argparse
import ipaddress
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--config', type=Path, default=ROOT / 'deploy/.env.release')
parser.add_argument('--app-commit', help='Full commit containing the rendered app manifests; renders the Flux registration too')
parser.add_argument('--output', type=Path, default=ROOT / 'deploy')
args = parser.parse_args()
try:
    values = {}
    for line in args.config.read_text().splitlines():
        line = line.strip()
        if line and not line.startswith('#'):
            key, value = line.split('=', 1)
            if key in values:
                raise ValueError(f'Duplicate setting: {key}')
            values[key] = value.strip()
    for key in ['API_IMAGE', 'FRONTEND_IMAGE', 'WORKER_IMAGE', 'RUNNER_IMAGE', 'POSTGRES_IMAGE']:
        if not re.fullmatch(r'[a-z0-9./_-]+@sha256:[a-f0-9]{64}', values[key]):
            raise ValueError(f'{key} must be an immutable image reference ending in @sha256:<64 hex characters>')
    if not re.fullmatch(r'[a-f0-9]{12}', values['RELEASE_ID']):
        raise ValueError('RELEASE_ID must be the first 12 characters of the image build commit')
    if not re.fullmatch(r'[a-z0-9][a-z0-9.-]*', values['DB_NODE']):
        raise ValueError('DB_NODE must be a Kubernetes node hostname')
    for key in ['DB_NODE_IP', 'GRADING_HOST_IP']:
        address = ipaddress.IPv4Address(values[key])
        if not address.is_private or address.is_loopback or address.is_link_local:
            raise ValueError(f'{key} must be the actual private host/node IPv4 address')
    pod_network = ipaddress.IPv4Network(values['POD_CIDR'], strict=True)
    if not pod_network.is_private or pod_network.prefixlen == 0:
        raise ValueError('POD_CIDR must be the actual private Kubernetes pod network')
    for cidr in values['TRUSTED_PROXIES'].split(','):
        network = ipaddress.ip_network(cidr, strict=True)
        if not network.is_private or network.prefixlen == 0:
            raise ValueError('Trusted proxy CIDRs must be explicit private pod/node networks')
    if not re.fullmatch(r'[1-9][0-9]*(Gi|Ti)', values['POSTGRES_STORAGE']):
        raise ValueError('POSTGRES_STORAGE must be a capacity such as 10Gi')
    if args.app_commit:
        if not re.fullmatch(r'[a-f0-9]{40}', args.app_commit):
            raise ValueError('--app-commit must be a full Git commit SHA')
        values['APP_RELEASE_COMMIT'] = args.app_commit
    for source in sorted((ROOT / 'deploy/templates').rglob('*')):
        if not source.is_file():
            continue
        relative = source.relative_to(ROOT / 'deploy/templates')
        if str(relative).startswith('homelab/clusters/') and not args.app_commit:
            continue
        content = source.read_text()
        for key, value in values.items():
            content = content.replace(f'__{key}__', value)
        unresolved = re.findall(r'__[A-Z_]+__', content)
        if unresolved:
            raise ValueError(f'{relative}: unresolved {unresolved}')
        destination = args.output / relative
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_text(content)
        print(destination)
except (OSError, ValueError, KeyError) as error:
    parser.exit(1, f'Release not rendered: {error}\n')
