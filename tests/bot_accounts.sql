CREATE TABLE Clientes(OId varchar(10),TelMovil varchar(20),DirEMail varchar(50),Empresa varchar(80),Apellidos varchar(80));
CREATE TABLE Lineas(Oid_Cliente varchar(10),SNB_asignado varchar(20),Activo bit,BloqueadoBA bit);
CREATE TABLE FacturasTel(Id int,IdCliente varchar(10),SNB varchar(20),Estado char(2),Autorizada bit,FEmision date,NroLegal varchar(10),V1_FechaVto date,V2_FechaVto date,V1_M_Final float,V2_M_Final float,FPago date);
CREATE TABLE GMS_Convenios(IdCnvP int,IdCliente varchar(10),SNB varchar(20),Estado int,NCuotas int,NFacts int,StrFacts varchar(500));
CREATE TABLE GMS_CuotasCnvP(IdCnvP int,NCuota int,Estado varchar(2),Monto float,FactsAfectadas varchar(500),Vencimiento date,FPago date);
INSERT Clientes VALUES('a','5491112345678','demo@example.com','Alex','');
INSERT Lineas VALUES('a','123456',1,0),('a','654321',1,0);
ALTER TABLE Clientes ADD DNI varchar(20),CUIT varchar(20);
ALTER TABLE Lineas ADD Calle varchar(50),Nro varchar(10),Piso varchar(10),Departamento varchar(10),Localidad varchar(40),ServicioTE bit,ServicioBA bit;
EXEC('UPDATE Clientes SET DNI=''30.123.456''');
EXEC('UPDATE Lineas SET Calle=CASE WHEN SNB_asignado=''123456'' THEN ''San Martin'' ELSE ''Zapiola'' END,Nro=''123'',Localidad=''OLAVARRIA'',ServicioBA=1');
INSERT FacturasTel VALUES(1,'a','123456','I',1,'20240101','A','20240110','20240120',100,110,null),
(2,'a','123456','C',1,'20240101','B','20240110','20240120',150,180,null),
(3,'a','123456','I',0,'20240101','C','20240110','20240120',150,180,null),
(4,'b','123456','I',1,'20240101','D','20240110','20240120',150,180,null);
INSERT GMS_Convenios VALUES(1,'a','123456',2,1,1,'2'),(2,'a','123456',4,1,1,'1');
INSERT GMS_CuotasCnvP VALUES(1,1,'I',85,'2','20240201','21000101'),(2,1,'X',500,'1','20240201',null);
