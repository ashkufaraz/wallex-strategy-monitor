"""Publish an expiring encrypted owner-setup endpoint, then remove it."""
import ftplib
import hashlib
import io
import os
import re
import ssl
import time
from pathlib import Path

digest=os.environ['SETUP_LEASE_HASH']
if not re.fullmatch(r'[a-f0-9]{64}',digest):
    raise ValueError('Invalid setup lease hash')
name='trading-admin-'+digest[:24]+'.php'
key='data/trading-setup-'+digest+'.key'
payload=Path(__file__).with_suffix('.php').read_text(encoding='utf-8').replace('__TOKEN_HASH__',digest).replace('__EXPIRES__',str(int(time.time())+600))
ftp=ftplib.FTP_TLS(context=ssl.create_default_context(),timeout=30)
try:
    ftp.connect(os.environ['FTP_HOST'],21)
    ftp.login(os.environ['FTP_USERNAME'],os.environ['FTP_PASSWORD'])
    ftp.prot_p();ftp.cwd(os.environ['FTP_REMOTE_DIR'])
    ftp.storbinary('STOR '+name,io.BytesIO(payload.encode()))
    print('Temporary encrypted owner-setup endpoint ready for ten minutes.',flush=True)
finally:
    ftp.close()
try:
    for _ in range(40):
        time.sleep(15)
finally:
    ftp=ftplib.FTP_TLS(context=ssl.create_default_context(),timeout=30)
    try:
        ftp.connect(os.environ['FTP_HOST'],21);ftp.login(os.environ['FTP_USERNAME'],os.environ['FTP_PASSWORD']);ftp.prot_p();ftp.cwd(os.environ['FTP_REMOTE_DIR'])
        for path in [name,key]:
            try:ftp.delete(path)
            except ftplib.error_perm as e:
                if not str(e).startswith('550'):raise
        print('Temporary setup files removed.',flush=True)
    finally:ftp.close()
