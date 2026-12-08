import React, { useState, useRef, useEffect } from 'react';
import { Card } from '../components/UI';
import { organizationApi, paymentsApi } from '../services/apiService';
import ChangePasswordCard from '../components/cards/settingsCards/ChangePasswordCard';
import { useLocation } from 'react-router-dom';
import LicenceCard from '../components/cards/settingsCards/LicenceCard';
import PaymentGatewayCard from '../components/cards/settingsCards/PaymentGatewayCard';

interface SettingsPageProps {
  onSave: (msg: string) => void;
}

export const SettingsPage: React.FC<SettingsPageProps> = ({  onSave }) => {
  const location = useLocation();

  // --- FORM STATE ---
  const formRef = useRef<HTMLFormElement>(null);
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [orgSettings, setOrgSettings] = useState<any>({});

  // --- GENERAL SETTINGS ---
  const [generalForm, setGeneralForm] = useState({
    isp_legal_name: '',
    acronym: '',
    support_hotline: '',
    business_address: '',
    trial_duration: 30,
    trial_unit: 'minutes',
    business_logo: ''
  });

  const [oltForm, setOltForm] = useState({
    provider: 'easytech',
    olt_ip: '',
    olt_username: '',
    olt_password: '',
    smartolt_api_url: '',
    smartolt_api_token: '',
    smartolt_webhook_secret: ''
  });
  const [oltCredentialsConfigured, setOltCredentialsConfigured] = useState({
    easytechPassword: false,
    smartoltToken: false,
    smartoltWebhookSecret: false
  });

  // --- SMS GATEWAY ---
  const [smsForm, setSmsForm] = useState({
    provider: '',
    sender_id: '',
    api_key: '',
    api_username: ''
  });

  // --- WHATSAPP GATEWAY ---
  const [whatsappForm, setWhatsappForm] = useState({
    phone_number: '',
    access_token: '',
    phone_number_id: '',
    business_account_id: '',
    meta_callback_url: 'https://api.easytech.com/webhooks/whatsapp',
    webhook_verify_token: ''
  });

  // --- EMAIL GATEWAY ---
  const [emailForm, setEmailForm] = useState({
    provider: 'resend',
    api_key: '',
    from_address: '',
    from_name: ''
  });

  // --- LICENCE STATE ---
  const [mode, setMode] = useState('');
  
  useEffect(() => {
    // Pathname looks like "/management/sites"
    const pathParts = location.pathname.split('/').filter(Boolean); // filter(Boolean) removes empty strings
    
    if (pathParts[1]) {
      setMode(pathParts[1]);
    } else {
      setMode('');
    }
  }, [location.pathname]);
  
  // Collect form data based on current mode
  const collectFormData = () => {
    switch (mode) {
      case 'general':
        return generalForm;
      case 'olt-gateway':
        return oltForm;
      case 'sms-gateway':
        return smsForm;
      case 'whatsapp-gateway':
        return whatsappForm;
      case 'email-gateway':
        return { ...emailForm, provider: 'resend' };
      default:
        return {};
    }
  };

  // Fetch settings from database on component mount or mode change
  React.useEffect(() => {
    const fetchSettings = async () => {
      try {
        const response = await organizationApi.get();
        const orgSettings = response?.settings || {};
        const oltSettings = orgSettings['olt-gateway'] || {};
        const generalSettings = orgSettings.general || {};
        const smsSettings = orgSettings['sms-gateway'] || {};
        const whatsappSettings = orgSettings['whatsapp-gateway'] || {};
        const emailSettings = orgSettings['email-gateway'] || {};

        setOrgSettings(response || {});

        // Load settings for all forms; if a value is missing from backend, keep current form value
        setGeneralForm(prev => ({
          ...prev,
          ...generalSettings,
          acronym: response?.acronym || generalSettings.acronym || prev.acronym
        }));

        const {
          olt_password_configured,
          smartolt_api_token_configured,
          smartolt_webhook_secret_configured,
          ...savedOltSettings
        } = oltSettings;
        setOltForm(prev => ({
          ...prev,
          ...savedOltSettings,
          olt_password: '',
          smartolt_api_token: '',
          smartolt_webhook_secret: ''
        }));
        setOltCredentialsConfigured({
          easytechPassword: Boolean(olt_password_configured),
          smartoltToken: Boolean(smartolt_api_token_configured),
          smartoltWebhookSecret: Boolean(smartolt_webhook_secret_configured)
        });

        setSmsForm(prev => ({
          ...prev,
          ...smsSettings
        }));

        setWhatsappForm(prev => ({
          ...prev,
          ...whatsappSettings
        }));

        setEmailForm({
          provider: 'resend',
          api_key: emailSettings.api_key || '',
          from_address: emailSettings.from_address || '',
          from_name: emailSettings.from_name || ''
        });

      } catch (err) {
        console.error('Failed to fetch settings:', err);
        // Silently fail - use defaults
      }
    };

    fetchSettings();
  }, [mode]);

  // Save settings to database
  const handleGlobalSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setIsLoading(true);

    try {
      const formData = collectFormData();
      
      // Prepare settings payload
      const settingsPayload: any = {
        settings: {
          [mode]: formData,
          ...(mode === 'sms-gateway' ? { 'whatsapp-gateway': whatsappForm } : {}),
        }
      };

      // If we're in general mode and acronym is provided, add it as a top-level field
      if (mode === 'general' && 'acronym' in formData) {
        settingsPayload.acronym = (formData as any).acronym;
      }

      // Call API to update organization settings
      await organizationApi.update(settingsPayload);
      if (mode === 'olt-gateway' && oltForm.smartolt_webhook_secret) {
        setOltCredentialsConfigured(prev => ({ ...prev, smartoltWebhookSecret: true }));
        setOltForm(prev => ({ ...prev, smartolt_webhook_secret: '' }));
      }

      // Success notification
      onSave(`Settings for ${mode.replace('-', ' ')} updated successfully`);

    } catch (err: any) {
      const errorMsg = err.message || 'Failed to save settings';
      setError(errorMsg);
      onSave(`Error: ${errorMsg}`);
    } finally {
      setIsLoading(false);
    }
  };

  const renderContent = () => {
    switch (mode) {
      case 'general':
        return (
          <div className="space-y-6">
            <Card title="Business Identity">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Business Logo</label>
                  <div className="flex items-center gap-4">
                    <div className="w-16 h-16 rounded-2xl bg-gray-100 dark:bg-slate-800 border border-gray-200 dark:border-slate-700 flex items-center justify-center overflow-hidden">
                      {generalForm.business_logo ? (
                        <img src={generalForm.business_logo} alt="Business Logo" className="w-full h-full object-contain" />
                      ) : (
                        <svg className="w-6 h-6 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 5h18M3 19h18M5 5v14M19 5v14" /></svg>
                      )}
                    </div>
                    <div className="flex-1">
                      <input
                        type="file"
                        accept="image/*"
                        onChange={async (e) => {
                          const file = e.target.files?.[0];
                          if (!file) return;
                          
                          try {
                            setIsLoading(true);
                            const formData = new FormData();
                            formData.append('logo', file);
                            
                            const response = await organizationApi.uploadLogo(formData);
                            
                            setGeneralForm({
                              ...generalForm,
                              business_logo: response.url
                            });
                            
                            onSave('Logo uploaded successfully');
                          } catch (err: any) {
                            const errorMsg = err.message || 'Failed to upload logo';
                            setError(errorMsg);
                            onSave(`Error: ${errorMsg}`);
                          } finally {
                            setIsLoading(false);
                          }
                        }}
                        className="block w-full text-xs text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-blue-50 file:text-blue-600 hover:file:bg-blue-100"
                      />
                      <p className="text-[10px] text-gray-400 mt-1">PNG/JPG recommended. Uploaded to server storage.</p>
                    </div>
                  </div>
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">ISP Legal Name</label>
                  <input 
                    type="text" 
                    value={generalForm.isp_legal_name}
                    required
                    onChange={e => setGeneralForm({ ...generalForm, isp_legal_name: e.target.value })}
                    placeholder="e.g. EasyTech Network Solutions"
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Company Acronym</label>
                  <input 
                    type="text" 
                    value={generalForm.acronym}
                    required
                    onChange={e => setGeneralForm({ ...generalForm, acronym: e.target.value.toUpperCase() })}
                    placeholder="e.g., ET, ISP, NET"
                    maxLength={5}
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold uppercase" 
                  />
                  <p className="text-xs text-gray-500 dark:text-gray-400 ml-1">Unique prefix for RADIUS usernames (max 5 chars)</p>
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Support Hotline</label>
                  <input 
                    type="tel" 
                    value={generalForm.support_hotline}
                    onChange={e => setGeneralForm({ ...generalForm, support_hotline: e.target.value })}
                    placeholder="e.g. +254 700 000 000"
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">
                    Trial Period
                  </label>
                  <div className="flex gap-2">
                    <input 
                      type="number" 
                      min="0"
                      value={generalForm.trial_duration || ''}
                      onChange={e => setGeneralForm({ ...generalForm, trial_duration: Number(e.target.value) })}
                      placeholder="Duration"
                      className="w-2/3 bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                    />
                    <select 
                      value={generalForm.trial_unit || 'days'}
                      onChange={e => setGeneralForm({ ...generalForm, trial_unit: e.target.value })}
                      className="w-1/3 bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold cursor-pointer"
                    >
                      <option value="minutes">Minutes</option>
                      <option value="hours">Hours</option>
                      <option value="days">Days</option>
                    </select>
                  </div>
                  <p className="text-xs text-gray-500 dark:text-gray-400 ml-1">Default grace period for new connections</p>
                </div>
                <div className="md:col-span-2 space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Business Office Address</label>
                  <textarea 
                    rows={2} 
                    value={generalForm.business_address}
                    onChange={e => setGeneralForm({ ...generalForm, business_address: e.target.value })}
                    placeholder="e.g. EasyTech Plaza, 4th Floor, Wing B, Nairobi, Kenya"
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white text-sm" 
                  />
                </div>
              </div>
            </Card>
          </div>
        );

      case 'licence': return ( <LicenceCard orgSettings={orgSettings} /> );

      case 'payment-gateway': return ( <PaymentGatewayCard onSave={onSave} /> );

      case 'olt-gateway':
        return (
          <div className="space-y-6">
            <Card title="OLT Gateway">
              <div className="space-y-6">
                <div className="max-w-xl space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Gateway Provider</label>
                  <select
                    value={oltForm.provider}
                    onChange={e => setOltForm({ ...oltForm, provider: e.target.value })}
                    className="w-full bg-white dark:bg-slate-900 border border-gray-300 dark:border-gray-600 rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold"
                  >
                    <option value="easytech">EasyTech Software</option>
                    <option value="smartolt">Smart OLT API</option>
                  </select>
                  <p className="text-xs text-gray-500 dark:text-gray-400 ml-1">
                    Choose the system used to connect to and manage your OLT.
                  </p>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                  {oltForm.provider === 'easytech' ? (
                    <>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">OLT IP Address or Hostname</label>
                        <input
                          type="text"
                          required
                          value={oltForm.olt_ip}
                          onChange={e => setOltForm({ ...oltForm, olt_ip: e.target.value })}
                          placeholder="e.g. 192.168.1.1"
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white text-sm"
                        />
                      </div>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">EasyTech Username</label>
                        <input
                          type="text"
                          required
                          autoComplete="username"
                          value={oltForm.olt_username}
                          onChange={e => setOltForm({ ...oltForm, olt_username: e.target.value })}
                          placeholder="OLT management username"
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white text-sm"
                        />
                      </div>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">EasyTech Password</label>
                        <input
                          type="password"
                          autoComplete="new-password"
                          value={oltForm.olt_password}
                          onChange={e => setOltForm({ ...oltForm, olt_password: e.target.value })}
                          placeholder={oltCredentialsConfigured.easytechPassword ? 'Leave blank to keep saved password' : 'OLT management password'}
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono text-sm"
                        />
                      </div>
                    </>
                  ) : (
                    <>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Smart OLT API URL</label>
                        <input
                          type="url"
                          required
                          value={oltForm.smartolt_api_url}
                          onChange={e => setOltForm({ ...oltForm, smartolt_api_url: e.target.value })}
                          placeholder="https://your-account.smartolt.com"
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white text-sm"
                        />
                      </div>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Smart OLT API Token</label>
                        <input
                          type="password"
                          autoComplete="new-password"
                          value={oltForm.smartolt_api_token}
                          onChange={e => setOltForm({ ...oltForm, smartolt_api_token: e.target.value })}
                          placeholder={oltCredentialsConfigured.smartoltToken ? 'Leave blank to keep saved token' : 'API token from Smart OLT'}
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono text-sm"
                        />
                      </div>
                      <div className="space-y-2">
                        <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Smart OLT Signing Secret</label>
                        <input
                          type="password"
                          autoComplete="new-password"
                          value={oltForm.smartolt_webhook_secret}
                          onChange={e => setOltForm({ ...oltForm, smartolt_webhook_secret: e.target.value })}
                          placeholder={oltCredentialsConfigured.smartoltWebhookSecret ? 'Leave blank to keep saved secret' : 'Signing secret from Smart OLT'}
                          className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono text-sm"
                        />
                        <p className="text-xs text-gray-500 dark:text-gray-400 ml-1">
                          Paste the full Standard Webhooks signing secret provided by Smart OLT.
                        </p>
                      </div>
                    </>
                  )}
                </div>
              </div>
            </Card>
          </div>
        );

      case 'sms-gateway':
        return (
          <div className="space-y-6">
            <Card title="SMS Provider Configuration">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Provider Service</label>
                  <select 
                    value={smsForm.provider}
                    onChange={e => setSmsForm({ ...smsForm, provider: e.target.value })}
                    className="w-full bg-white dark:bg-slate-900 border-none rounded-xl p-3 mt-1 focus:ring-2 focus:ring-blue-500 appearance-none text-gray-900 dark:text-white font-bold">
                    <option value="" disabled>Select provider</option>
                    <option value="Africa's Talking">Africa's Talking</option>
                    <option value="Twilio">Twilio</option>
                    <option value="Infobip">Infobip</option>
                    <option value="BulkSMS.com">BulkSMS.com</option>
                    <option value="Onfon">Onfon</option>
                  </select>
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Sender ID / Alphanumeric</label>
                  <input 
                    type="text" 
                    value={smsForm.sender_id}
                    onChange={e => setSmsForm({ ...smsForm, sender_id: e.target.value })}
                    placeholder="e.g. EASYTECH" 
                    className="w-full bg-white dark:bg-slate-900 border-none rounded-xl p-3 mt-1 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">API Key / Access Token</label>
                  <input 
                    type="password" 
                    value={smsForm.api_key}
                    onChange={e => setSmsForm({ ...smsForm, api_key: e.target.value })}
                    placeholder="••••••••••••••••" 
                    className="w-full bg-white dark:bg-slate-900 border-none rounded-xl p-3 mt-1 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono" 
                  />
                  <p className="text-[9px] text-gray-400 italic mt-1">
                    <span className="font-bold">Africa's Talking:</span> Use format "username:api_key" or just the API key
                  </p>
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">API Username (if applicable)</label>
                  <input 
                    type="text" 
                    value={smsForm.api_username}
                    onChange={e => setSmsForm({ ...smsForm, api_username: e.target.value })}
                    placeholder="e.g. easytech_admin" 
                    className="w-full bg-white dark:bg-slate-900 border-none rounded-xl p-3 mt-1 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                  />
                </div>
              </div>
            </Card>

            <Card title="Meta WhatsApp Cloud API">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">WhatsApp Phone Number</label>
                  <input type="tel" placeholder="e.g. +254 700 000 000"
                    value={whatsappForm.phone_number}
                    onChange={e => setWhatsappForm({ ...whatsappForm, phone_number: e.target.value })}
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" />
                </div>
                <div className="md:col-span-2 space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Permanent Access Token</label>
                  <input type="password" placeholder="EAABw..." 
                    value={whatsappForm.access_token}
                    onChange={e => setWhatsappForm({ ...whatsappForm, access_token: e.target.value })}
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono text-sm" />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Phone Number ID</label>
                  <input type="text" placeholder="e.g. 1092..." 
                    value={whatsappForm.phone_number_id}
                    onChange={e => setWhatsappForm({ ...whatsappForm, phone_number_id: e.target.value })}
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Business Account ID</label>
                  <input type="text" placeholder="e.g. 1045..." 
                    value={whatsappForm.business_account_id}
                    onChange={e => setWhatsappForm({ ...whatsappForm, business_account_id: e.target.value })}
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" />
                </div>
                <div className="md:col-span-2 p-4 bg-blue-50 dark:bg-blue-900/10 rounded-2xl border border-blue-100 dark:border-blue-900/20">
                  <div className="flex items-center gap-2 mb-2">
                    <svg className="w-4 h-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                    <p className="text-[10px] font-black uppercase text-blue-600 tracking-widest">Meta Webhook Configuration</p>
                  </div>
                   <div className="space-y-3">
                    <div>
                      <label className="text-[9px] font-bold text-gray-500 uppercase tracking-tighter">Callback URL</label>
                      <input type="url" placeholder="https://example.com/webhooks/whatsapp"
                        value={whatsappForm.meta_callback_url}
                        onChange={e => setWhatsappForm({ ...whatsappForm, meta_callback_url: e.target.value })}
                        className="w-full bg-white dark:bg-slate-900 border-none rounded-lg p-2 mt-1 focus:ring-1 focus:ring-blue-500 text-xs font-mono" />
                    </div>
                    <div>
                      <label className="text-[9px] font-bold text-gray-500 uppercase tracking-tighter">Webhook Verify Token</label>
                      <input type="text" placeholder="Set custom token for Meta verification" 
                        value={whatsappForm.webhook_verify_token}
                        onChange={e => setWhatsappForm({ ...whatsappForm, webhook_verify_token: e.target.value })}
                        className="w-full bg-white dark:bg-slate-900 border-none rounded-lg p-2 mt-1 focus:ring-1 focus:ring-blue-500 text-xs font-bold" />
                    </div>
                  </div>
                </div>
              </div>
            </Card>
            
            <div className="bg-blue-50 dark:bg-blue-900/10 p-4 rounded-2xl border border-blue-100 dark:border-blue-900/30 flex items-center gap-3">
              <svg className="w-5 h-5 text-blue-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
              <div className="text-xs text-blue-700 dark:text-blue-300 font-medium space-y-1">
                <p>Auto-notifications for expiry and payment confirmation require a valid SMS configuration.</p>
                <p className="text-[10px] mt-1"><strong>Testing Tips:</strong> Verify your API credentials in your provider dashboard</p>
              </div>
            </div>
          </div>
        );
      
      case 'email-gateway':
        return (
          <div className="space-y-6">
            <Card title="Resend Email Settings">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Resend API Key</label>
                  <input
                    type="password"
                    autoComplete="new-password"
                    required
                    value={emailForm.api_key}
                    onChange={e => setEmailForm({ ...emailForm, api_key: e.target.value })}
                    placeholder="re_..."
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-mono"
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Verified Sender Email</label>
                  <input
                    type="email"
                    required
                    value={emailForm.from_address}
                    onChange={e => setEmailForm({ ...emailForm, from_address: e.target.value })}
                    placeholder="notifications@your-domain.com"
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold" 
                  />
                </div>
                <div className="space-y-2">
                  <label className="text-[10px] font-black uppercase text-gray-400 tracking-widest ml-1">Sender Name</label>
                  <input
                    type="text"
                    value={emailForm.from_name}
                    onChange={e => setEmailForm({ ...emailForm, from_name: e.target.value })}
                    placeholder="Your ISP name"
                    className="w-full bg-gray-50 dark:bg-slate-800 border-none rounded-xl p-3 focus:ring-2 focus:ring-blue-500 text-gray-900 dark:text-white font-bold"
                  />
                </div>
                <p className="md:col-span-2 text-xs text-gray-500 dark:text-gray-400">
                  Use your ISP's Resend API key and a sender address verified in your Resend account.
                </p>
              </div>
            </Card>
          </div>
        );

      case 'change-password': return ( <ChangePasswordCard /> );

      default:
        return (
          <div className="py-20 text-center text-gray-400 flex flex-col items-center">
            <svg className="w-12 h-12 mb-4 opacity-20" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
            <p className="font-bold">Module Under Maintenance</p>
            <p className="text-xs italic mt-1">This specific configuration is being synced with the cloud.</p>
          </div>
        );
    }
  };

  return (
    <div className="animate-in slide-in-from-bottom-4 duration-500">
      <form ref={formRef} onSubmit={handleGlobalSave}>
        {renderContent()}

        {/* Error Alert */}
        {error && (
          <div className="mt-6 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-xl flex items-center gap-3">
            <svg className="w-5 h-5 text-red-600 dark:text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            <span className="text-sm font-semibold text-red-700 dark:text-red-300">{error}</span>
          </div>
        )}

        {mode !== 'licence' && mode !== 'change-password' && mode !== 'payment-gateway' && (
          <div className="mt-8 flex justify-end">
            <button 
              type="submit" 
              disabled={isLoading}
              className="bg-blue-600 hover:bg-blue-700 disabled:bg-gray-400 disabled:cursor-not-allowed text-white font-bold px-8 py-3 rounded-xl shadow-lg shadow-blue-500/20 transition-all flex items-center space-x-2 active:scale-95"
            >
              {isLoading ? (
                <>
                  <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></div>
                  <span>Saving...</span>
                </>
              ) : (
                <>
                  <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 13l4 4L19 7" /></svg>
                  <span>Apply Changes</span>
                </>
              )}
            </button>
          </div>
        )}
      </form>
    </div>
  );
};